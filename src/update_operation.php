<?php
declare(strict_types=1);

require_once __DIR__.'/update_state.php';
require_once __DIR__.'/update_recovery.php';
require_once __DIR__.'/native_source.php';

/** One installation-wide update operation. Its journal belongs to the
 * existing private activation gate, not the Native/business operation DB. */
function growthUpdateOperation(string $root): ?array {
    $op=growthUpdateReadState($root,'update.json');
    if ($op===null) return null;
    if (($op['format_version']??null)!==1||!is_string($op['id']??null)||
        !preg_match('/^[a-f0-9]{32}$/D',$op['id'])||
        !in_array($op['phase']??null,['queued','download','staged','preparing','prepared',
            'migrating','migrated','activating','activated','awaiting_web','complete','rolling_back','rollback_activated','rolled_back'],true)||
        !is_array($op['before']??null)||!is_array($op['selected']??null))
        throw new RuntimeException('update_operation_state_invalid');
    return $op;
}
function growthUpdateOperationDir(string $root,string $id,bool $create=false): string {
    if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new RuntimeException('update_operation_id_invalid');
    $gate=growthGateDirectory($root);
    if ($gate===null) throw new RuntimeException('update_adoption_required');
    $dir=$gate.'/update-'.$id;
    if ($create&&!is_dir($dir)&&@mkdir($dir,0700)) growthGateSyncDirectory($gate);
    growthUpdatePrivateTree($dir);
    if (lstat($dir)['uid']!==lstat($gate)['uid']) throw new RuntimeException('update_operation_storage_unavailable');
    return $dir;
}
function growthUpdateDir(string $parent,string $name): string {
    $dir=$parent.'/'.$name;
    if (!is_dir($dir)&&@mkdir($dir,0700)) growthGateSyncDirectory($parent);
    growthUpdatePrivateTree($dir);
    if (lstat($dir)['uid']!==lstat($parent)['uid']) throw new RuntimeException('update_operation_storage_unavailable');
    return $dir;
}
/** Only dispose of an operation-owned private subtree. No live path,
 * symlink, or foreign owner is traversed. */
function growthUpdateDispose(string $path): void {
    if (growthUpdateFileAbsent($path)) return;
    $st=lstat($path);$parent=lstat(dirname($path));
    if (!$st||!$parent||$st['uid']!==$parent['uid'])
        throw new RuntimeException('update_cleanup_path_invalid');
    if (($st['mode']&0170000)===0040000) {
        growthUpdatePrivateTree($path);
        $names=scandir($path);
        if ($names===false) throw new RuntimeException('update_cleanup_path_invalid');
        foreach ($names as $name) if ($name!=='.'&&$name!=='..') growthUpdateDispose($path.'/'.$name);
        if (!rmdir($path)) throw new RuntimeException('update_cleanup_failed');
    } elseif (($st['mode']&0170000)===0100000&&$st['nlink']===1) {
        if (!unlink($path)) throw new RuntimeException('update_cleanup_failed');
    } else throw new RuntimeException('update_cleanup_path_invalid');
    growthGateSyncDirectory(dirname($path));
}
function growthUpdateSaveOperation(string $root,array &$op,?string $phase=null,?array $error=null): void {
    if ($phase!==null) $op['phase']=$phase;
    $op['error']=$error;$op['updated_at']=gmdate('c');
    growthUpdateWriteState(growthGateDirectory($root),'update.json',$op);
}
function growthUpdateTerminal(array $op): bool {
    return in_array($op['phase'],['complete','rolled_back'],true);
}
function growthUpdateLock(string $root) {
    if (is_resource($GLOBALS['growth_update_control_lock']??null)) {
        $fp=$GLOBALS['growth_update_control_lock'];unset($GLOBALS['growth_update_control_lock']);return $fp;
    }
    $dir=growthGateDirectory($root);
    if ($dir===null) throw new RuntimeException('update_adoption_required');
    $fp=growthGateFile($dir,'update.lock',true);
    if (!flock($fp,LOCK_EX|LOCK_NB)) {fclose($fp);throw new RuntimeException('update_worker_active');}
    return $fp;
}
/** A detached launcher may return before the worker acquires its lock.
 * A short handoff grace is not evidence that a worker is running. Once
 * elapsed, explicit recovery remains possible; no automatic retry. */
function growthUpdateLaunchPending(array $op): bool {
    $launched=strtotime($op['launched_at']??'');
    return !growthUpdateTerminal($op)&&($op['error']??null)===null&&isset($op['launch_id'])&&
        ($op['worker_launch_id']??null)!==$op['launch_id']&&$launched!==false&&
        time()>=$launched&&time()-$launched<10;
}
/** The operation lock also fences a detached attempt, not just the
 * installation. A queued child may outlive its launcher or handoff grace.
 * Never acknowledge a newer attempt or replay an already claimed attempt. */
// Called only by the lock owner after checking the current operation and
// allowed action. Queue identity and acknowledgment have one journal owner.
function growthUpdateQueueLaunch(string $root,array &$op,string $action): string {
    $launch=bin2hex(random_bytes(16));
    $op['launch_id']=$launch;$op['launch_action']=$action;$op['launched_at']=gmdate('c');
    growthUpdateSaveOperation($root,$op);
    return $launch;
}
function growthUpdateAssertLaunch(array $op,string $action,?string $launch): void {
    if ($launch===null) return; // Explicit foreground CLI request.
    if (!preg_match('/^[a-f0-9]{32}$/D',$launch)||
        ($op['launch_id']??null)!==$launch||($op['launch_action']??null)!==$action||
        ($op['worker_launch_id']??null)===$launch)
        throw new RuntimeException('update_worker_launch_superseded');
}
function growthUpdateWorkerStarted(string $root,array &$op,string $action,?string $launch): void {
    growthUpdateAssertLaunch($op,$action,$launch);
    if ($launch===null) {
        // An explicit foreground run/recovery takes ownership while holding
        // the same lock. Any older detached command remains superseded.
        $launch=bin2hex(random_bytes(16));
        $op['launch_id']=$launch;$op['launch_action']=$action;$op['launched_at']=gmdate('c');
    }
    $op['worker_started_at']=gmdate('c');$op['worker_launch_id']=$launch;
    growthUpdateSaveOperation($root,$op);
}
function growthUpdateOperationView(string $root,?array &$op=null): ?array {
    $op=growthUpdateOperation($root);
    if ($op===null) return null;
    $fp=growthGateFile(growthGateDirectory($root),'update.lock');
    try {
        $running=!flock($fp,LOCK_EX|LOCK_NB);
        $op=growthUpdateOperation($root);
    } finally {fclose($fp);}
    if ($op===null) return null;
    $starting=!$running&&growthUpdateLaunchPending($op);
    return ['id'=>$op['id'],'phase'=>$op['phase'],'running'=>$running,'starting'=>$starting,
        'version'=>$op['selected']['version'],'release_id'=>$op['selected']['release_id'],
        'created_at'=>$op['created_at'],'updated_at'=>$op['updated_at'],'error'=>$op['error']??null,
        'launched_at'=>$op['launched_at']??null,
        'worker_started_at'=>(!isset($op['launch_id'])||($op['worker_launch_id']??null)===$op['launch_id'])?($op['worker_started_at']??null):null,
        'cli_verified'=>$op['cli_verified']??null,'web_verified'=>$op['web_verified']??null,
        'maintenance_pending'=>growthGatePending(growthGateDirectory($root)),
        'can_continue'=>!$running&&!$starting&&!growthUpdateTerminal($op)];
}
/** HTTP deployment is independent of Bearer authentication, which is
 * also used by CLI. An absent/null declaration preserves the conservative
 * historical inference until the operator describes the actual deployment. */
function growthUpdateRequiresWeb(array $config): bool {
    $api=$config['http_api_served']??null;
    if ($api!==null&&!is_bool($api)) throw new RuntimeException('update_http_api_served_invalid');
    return isset($config['owner_web'])||($api??!empty($config['api_principals']));
}
function growthUpdateBegin(string $root,array $config,array $pin): array {
    growthUpdateRequiresWeb($config);
    $lock=growthUpdateLock($root);$own=!array_key_exists('growth_runtime_lease',$GLOBALS);
    try {
        $current=growthUpdateOperation($root);
        if ($current!==null&&!growthUpdateTerminal($current)) {
            growthReleaseAssertSame($current['selected'],$pin);
            return $current;
        }
        if ($own) growthGateAdmit($root);
        $installed=growthUpdateInstalled($root,$config);
        if (!$installed['verified']) throw new RuntimeException('update_installed_identity_unconfirmed');
        if (($installed['version']??null)!==null&&version_compare(substr($pin['version'],1),substr($installed['version'],1),'<='))
            throw new RuntimeException('update_release_not_newer');
        $before=growthUpdateReadState($root,'installed.json');
        if ($current!==null) {
            $oldDir=growthUpdateOperationDir($root,$current['id']);
            growthUpdateWriteState($oldDir,'receipt.json',$current);
        }
        $id=bin2hex(random_bytes(16));
        $op=['format_version'=>1,'id'=>$id,'phase'=>'queued','selected'=>$pin,'before'=>$before,
            'generation'=>bin2hex(random_bytes(16)),'created_at'=>gmdate('c'),'error'=>null];
        if ($current!==null&&!isset($current['database_backup'])) $op['superseded_code_operation']=$current['id'];
        growthUpdateOperationDir($root,$id,true);
        growthUpdateSaveOperation($root,$op);
        return $op;
    } finally {
        if ($own&&array_key_exists('growth_runtime_lease',$GLOBALS)) {
            if (is_resource($GLOBALS['growth_runtime_lease'])) fclose($GLOBALS['growth_runtime_lease']);
            unset($GLOBALS['growth_runtime_lease'],$GLOBALS['growth_runtime_serving']);
        }
        fclose($lock);
    }
}
/** This release path uses a byte-compatible admission/control boundary.
 * A future boundary change needs its own qualified transition; it is not
 * an adjacent-version rule or permanent version ceiling. */
function growthUpdateBoundary(array $before,array $after): void {
    foreach (['api.php','openapi.php','owner.php','src/runtime_gate.php','scripts/update.php'] as $name)
        if (!isset($before['members'][$name],$after['members'][$name])||
            $before['members'][$name]['sha256']!==$after['members'][$name]['sha256']||
            $before['members'][$name]['size']!==$after['members'][$name]['size'])
            throw new RuntimeException('update_boundary_transition_unqualified');
    foreach (['src/update_target.php','src/update_operation.php','src/update_cli.php'] as $name)
        if (!isset($after['members'][$name])) throw new RuntimeException('update_target_contract_missing');
}
function growthUpdateTargetCall(string $root,string $target,string $configPath,string $manifestPath,
    array $manifest,string $mode): array {
    if (!growthUpdateVerifyTree($target,$manifest)['verified'])
        throw new RuntimeException('update_target_tree_unverified');
    $operation=growthUpdateOperation($root);
    $expectedTarget=$operation['before']['analytics_target']??null;
    if (!growthUpdateDigest($expectedTarget)||!is_string($operation['id']??null))
        throw new RuntimeException('update_operation_state_invalid');
    $configDigest=growthUpdateConfigDigest($configPath);
    if (in_array($mode,['schema','migrate'],true)&&isset($operation['preflight_config_sha256'])&&
        $configDigest!==$operation['preflight_config_sha256'])
        throw new RuntimeException('update_config_changed_during_activation');
    if (growthUpdateTarget(growthConfig($configPath))!==$expectedTarget)
        throw new RuntimeException('update_installed_database_changed');
    $php=growthGeneratorPhp();$stderr=tmpfile();
    if (!$stderr) throw new RuntimeException('update_target_diagnostics_unavailable');
    $descriptors=[0=>['pipe','r'],1=>['pipe','w'],2=>$stderr];
    $env=growthUpdateProcessEnvironment();
    if ($mode==='migrate') {
        growthUpdateRequireDrain($root);
        $lease=$GLOBALS['growth_runtime_maintenance_lease']??null;
        if (!is_resource($lease)) throw new RuntimeException('update_target_drain_required');
        $descriptors[3]=$lease;$env['GROWTH_ACTIVATION_FD']='3';
    }
    try {
        $sha=hash_file('sha256',$manifestPath);
        if (!is_string($sha)) throw new RuntimeException('release_manifest_unavailable');
        $p=@proc_open([$php,'-d','opcache.enable_cli=0',$target.'/src/update_target.php',
            $root,$configPath,$manifestPath,$sha,$mode,$operation['id'],$expectedTarget,$configDigest],$descriptors,$pipes,$target,$env);
        if (!is_resource($p)) throw new RuntimeException('update_target_process_unavailable');
        fclose($pipes[0]);$raw=stream_get_contents($pipes[1]);fclose($pipes[1]);$exit=proc_close($p);
        $r=is_string($raw)?json_decode($raw,true):null;
        if ($exit!==0||!is_array($r)||!($r['ok']??false)) {
            $code=$r['error']['code']??'update_target_process_failed';
            if (!is_string($code)||!preg_match('/^[a-z][a-z0-9_]+$/D',$code)) $code='update_target_process_failed';
            throw new RuntimeException($code);
        }
        if (($r['runtime_sha256']??null)!==$manifest['runtime_sha256']) throw new RuntimeException('update_target_identity_mismatch');
        return $r;
    } finally {fclose($stderr);}
}
function growthUpdateApplied(array $status): void {
    foreach ($status as $item) if (($item['state']??null)!=='applied')
        throw new RuntimeException('update_target_schema_unverified');
}
/** Use only the selected release's actual pinned assets. Optional fetch
 * callable is an internal fixture seam, never accepted from a request. */
function growthUpdateStageOperation(string $root,array &$op,string $dir,?callable $fetch=null): array {
    $download=$dir.'/download';$stage=$dir.'/stage';
    if (!isset($op['target'])) {
        growthUpdateSaveOperation($root,$op,'download');
        growthUpdateDispose($download);growthUpdateDispose($stage);
        growthUpdateDir($dir,'download');growthUpdateDir($dir,'stage');
        $fetched=$fetch===null?growthReleaseFetch($op['selected']['release_id'],$download,true,$op['selected']):
            $fetch($op['selected'],$download);
        growthReleaseAssertSame($op['selected'],$fetched['release']);
        $raw=$fetched['manifest_raw'];$release=$fetched['release'];
        $m=growthReleaseVerifyManifest($raw,$release);
        // Always stage through the shared archive/member verifier, including fixtures.
        growthUpdateStage($fetched['archive'],$m,$stage);
        $op['target']=['manifest_raw'=>$raw,'manifest_sha256'=>hash('sha256',$raw),'release'=>$release];
        growthUpdateSaveOperation($root,$op,'staged');
    }
    $target=$op['target'];$m=growthReleaseVerifyManifest($target['manifest_raw'],$target['release']);
    growthReleaseAssertSame($op['selected'],$target['release']);
    if (!growthUpdateVerifyTree($stage,$m)['verified'])
        throw new RuntimeException('release_stage_verification_failed');
    $path=$dir.'/target.manifest.json';
    if (growthUpdateFileAbsent($path)) growthUpdateWriteBytes($dir,'target.manifest.json',$target['manifest_raw']);
    if (!growthUpdateFileMatches($path,['size'=>strlen($target['manifest_raw']),'sha256'=>$target['manifest_sha256']]))
        throw new RuntimeException('update_target_manifest_unavailable');
    return $m;
}
function growthUpdateBefore(array $op): array {
    return growthUpdateManifest($op['before']['manifest_raw'],$op['before']['manifest_sha256']);
}
function growthUpdateConfigDigest(string $path): string {
    clearstatcache(true,$path);$sha=@hash_file('sha256',$path);
    if (!is_string($sha)) throw new RuntimeException('config_unreadable');
    return $sha;
}
function growthUpdatePreflight(string $root,string $configPath,array &$op,string $dir,array $after): void {
    $digest=growthUpdateConfigDigest($configPath);
    // The digest binds configuration within an activation attempt. It
    // cannot establish that independent Native source/schema/access still
    // matches an earlier inspection, including after process interruption.
    growthUpdateTargetCall($root,$dir.'/stage',$configPath,$dir.'/target.manifest.json',$after,'inspect');
    if (growthUpdateConfigDigest($configPath)!==$digest)
        throw new RuntimeException('update_config_changed_during_preflight');
    // A required backup tool must be usable before we drain writers, not
    // discovered missing after preparing a schema-changing activation.
    if (growthUpdateMigrationLineage(growthUpdateBefore($op),$after)&&!isset($op['database_backup']))
        growthUpdateExecutable(growthConfig($configPath),'backup');
    $op['preflight_config_sha256']=$digest;
    growthUpdateSaveOperation($root,$op);
}
function growthUpdateAssertTargetConfig(array $config,array $op): void {
    if (growthUpdateTarget($config)!==($op['before']['analytics_target']??null))
        throw new RuntimeException('update_installed_database_changed');
}
function growthUpdateInstalledRecord(array $op): array {
    return ['format_version'=>1,'provenance'=>'official','manifest_raw'=>$op['target']['manifest_raw'],
        'manifest_sha256'=>$op['target']['manifest_sha256'],'release'=>$op['target']['release'],
        'analytics_target'=>$op['before']['analytics_target'],'adopted_at'=>$op['created_at']];
}
function growthUpdateActivate(string $root,string $configPath,array &$op,string $dir,array $before,array $after): void {
    $stage=$dir.'/stage';$backup=growthUpdateDir($dir,'previous');$manifestPath=$dir.'/target.manifest.json';
    $identity=['kind'=>'update_release','id'=>$op['id'],'target'=>$op['before']['analytics_target']];
    growthGateMaintenance($root,$identity,function()use($root,$configPath,&$op,$dir,$before,$after,$stage,$backup,$manifestPath) {
        $config=growthConfig($configPath);growthUpdateAssertTargetConfig($config,$op);
        $installed=growthUpdateReadState($root,'installed.json');
        if ($installed!==$op['before']&&$installed!==growthUpdateInstalledRecord($op))
            throw new RuntimeException('update_installed_identity_changed');
        try {
            growthUpdatePreflight($root,$configPath,$op,$dir,$after);
            $config=growthConfig($configPath);growthUpdateAssertTargetConfig($config,$op);
            growthUpdateRequiresWeb($config);
            if (growthUpdateConfigDigest($configPath)!==$op['preflight_config_sha256'])
                throw new RuntimeException('update_config_changed_during_activation');
            if (!isset($op['prepared'])) {
                if ($installed!==$op['before']||!growthUpdateInstalled($root,$config)['verified'])
                    throw new RuntimeException('update_installed_identity_unconfirmed');
                growthUpdateSaveOperation($root,$op,'preparing');
                $op['prepared']=growthUpdatePrepareManaged($root,$before,$after,$stage,$backup);
                growthUpdateSaveOperation($root,$op,'prepared');
            }
            $newMigrations=growthUpdateMigrationLineage($before,$after);
            if (!in_array($op['phase'],['migrated','activating','activated'],true)) {
                if ($newMigrations) {
                    $recovery=growthUpdateDir($dir,'recovery');
                    if (!isset($op['database_backup'])) {
                        $op['database_backup']=growthUpdateDatabaseBackup($root,$config,$recovery);
                        growthUpdateSaveOperation($root,$op,'prepared');
                    }
                    growthUpdateVerifyDatabaseBackup($config,$recovery,$op['database_backup']);
                }
                if (growthUpdateConfigDigest($configPath)!==$op['preflight_config_sha256'])
                    throw new RuntimeException('update_config_changed_during_activation');
                if ($newMigrations) growthUpdateSaveOperation($root,$op,'migrating');
                $r=growthUpdateTargetCall($root,$stage,$configPath,$manifestPath,$after,$newMigrations?'migrate':'schema');
                growthUpdateApplied($r['schema']);
                growthUpdateSaveOperation($root,$op,'migrated');
            }
            // Re-observe schema and actual Native prerequisites at the
            // replacement boundary, including after a potentially lengthy
            // migration or interrupted preparation. A journal phase is not
            // current dependency evidence.
            growthUpdateApplied(growthUpdateTargetCall($root,$stage,$configPath,$manifestPath,$after,'inspect')['schema']);
            if (growthUpdateConfigDigest($configPath)!==($op['preflight_config_sha256']??null))
                throw new RuntimeException('update_config_changed_during_activation');
            growthUpdateSaveOperation($root,$op,'activating');
            growthUpdateTransitionManaged($root,$before,$after,$stage,$backup,$op['prepared']);
            if (growthUpdateConfigDigest($configPath)!==($op['preflight_config_sha256']??null))
                throw new RuntimeException('update_config_changed_during_activation');
            growthUpdatePublishServing($root,$before,$after,$op['generation']);
            growthUpdateWriteState(growthGateDirectory($root),'installed.json',growthUpdateInstalledRecord($op));
            growthUpdateSaveOperation($root,$op,'activated');
        } catch(Throwable $e) {
            // Pre-mutation failures need not strand a healthy previous
            // runtime behind a pending marker. Once migration/activation
            // began, retain the exact marker and forward-recovery identity.
            if ($installed===$op['before']&&growthUpdateUnapplied($root,$config,$op)) {
                growthUpdateSaveOperation($root,$op,null,growthError($e,$op['phase']));
                return;
            }
            throw $e;
        }
    });
    if ($op['error']!==null) throw new RuntimeException($op['error']['code']);
}
function growthUpdateFinish(string $root,string $configPath,array &$op,string $dir,array $after): void {
    $config=growthConfig($configPath);growthUpdateAssertTargetConfig($config,$op);
    if (growthUpdateReadState($root,'installed.json')!==growthUpdateInstalledRecord($op))
        throw new RuntimeException('update_installed_identity_changed');
    $r=growthUpdateTargetCall($root,$root,$configPath,$dir.'/target.manifest.json',$after,'verify');
    if (($r['serving']['generation']??null)!==$op['generation'])
        throw new RuntimeException('update_target_serving_unverified');
    $op['cli_verified']=['at'=>gmdate('c'),'serving'=>$r['serving']];
    // A real serving-SAPI readback is a separate acceptance fact.
    // CLI-only installations do not need a fabricated HTTP probe.
    $web=growthUpdateRequiresWeb($config);
    growthUpdateSaveOperation($root,$op,$web?'awaiting_web':'complete');
    if (!$web) growthUpdateCleanCompleted($root,$op,$dir);
}
function growthUpdateCleanStage(string $dir): void {
    foreach (['download','stage'] as $name) growthUpdateDispose($dir.'/'.$name);
}
function growthUpdateCleanCompleted(string $root,array $op,string $dir): void {
    growthUpdateCleanStage($dir);
    if (!isset($op['superseded_code_operation'])) return;
    $id=$op['superseded_code_operation'];
    if (!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||$id===$op['id'])
        throw new RuntimeException('update_cleanup_path_invalid');
    $gate=growthGateDirectory($root);$old=$gate.'/update-'.$id;
    if (growthUpdateFileAbsent($old)) return;
    $receipt=growthGateReadState($old,'receipt.json');
    if (($receipt['id']??null)!==$id||!growthUpdateTerminal($receipt)||isset($receipt['database_backup']))
        throw new RuntimeException('update_cleanup_identity_unverified');
    growthUpdateDispose($old);
}
function growthUpdateRun(string $root,string $configPath,string $id,?callable $fetch=null,?string $launch=null): array {
    if (PHP_SAPI!=='cli') throw new RuntimeException('update_worker_cli_required');
    $lock=growthUpdateLock($root);
    try {
        $op=growthUpdateOperation($root);
        if ($op===null||$op['id']!==$id) throw new RuntimeException('update_operation_not_found');
        growthUpdateAssertLaunch($op,'worker',$launch);
        if (growthUpdateTerminal($op)) return $op;
        if (in_array($op['phase'],['rolling_back','rollback_activated'],true)) throw new RuntimeException('update_recovery_in_progress');
        growthUpdateWorkerStarted($root,$op,'worker',$launch);
        try {
            $dir=growthUpdateOperationDir($root,$id);
            $config=growthConfig($configPath);growthUpdateAssertTargetConfig($config,$op);
            growthUpdateRequiresWeb($config);
            $before=growthUpdateBefore($op);
            $after=growthUpdateStageOperation($root,$op,$dir,$fetch);
            growthUpdateBoundary($before,$after);
            growthUpdateMigrationLineage($before,$after);
            $pending=growthGatePending(growthGateDirectory($root));
            if (!isset($op['snapshot_ready'])&&!isset($op['prepared'])) {
                // Verify the current runtime and selected target before
                // closing admission. The private snapshot also keeps the
                // authenticated maintenance control available throughout drain.
                if ($pending) throw new RuntimeException('update_preparation_identity_conflict');
                if (growthUpdateReadState($root,'installed.json')!==$op['before']||
                    !growthUpdateInstalled($root,$config)['verified'])
                    throw new RuntimeException('update_installed_identity_unconfirmed');
                growthUpdatePreflight($root,$configPath,$op,$dir,$after);
                growthUpdateSnapshotManaged($root,$before,$dir.'/stage',growthUpdateDir($dir,'previous'));
                $op['snapshot_ready']=true;
                growthUpdateSaveOperation($root,$op,'staged');
            } elseif (!$pending) {
                // On retry, staged bytes and a previous inspection do not
                // prove Native compatibility. Recheck before any new drain.
                // If resuming after activation, retire the earlier CLI
                // readback until this attempt has re-established it.
                if ($op['phase']==='awaiting_web') {
                    unset($op['cli_verified']);
                    growthUpdateSaveOperation($root,$op,'activated');
                }
                growthUpdatePreflight($root,$configPath,$op,$dir,$after);
            }
            if (!in_array($op['phase'],['activated','awaiting_web'],true)||$pending)
                growthUpdateActivate($root,$configPath,$op,$dir,$before,$after);
            growthUpdateFinish($root,$configPath,$op,$dir,$after);
            return $op;
        } catch(Throwable $e) {
            growthUpdateSaveOperation($root,$op,null,growthError($e,$op['phase']));
            throw $e;
        }
    } finally {fclose($lock);}
}

/** Start the same worker used by trusted CLI. The launcher has no command
 * or executable input from an HTTP client. Launch success is not update
 * success; the journal and worker lock are authoritative. */
function growthUpdateLaunch(string $root,string $configPath,string $id,string $action='worker'): void {
    if (!in_array($action,['worker','rollback'],true)) throw new RuntimeException('update_worker_action_invalid');
    $lock=growthUpdateLock($root);
    try {
        $op=growthUpdateOperation($root);
        if ($op===null||$op['id']!==$id) throw new RuntimeException('update_operation_not_found');
        if (growthUpdateTerminal($op)) return;
        if (growthUpdateLaunchPending($op)) {
            if (($op['launch_action']??'worker')===$action) return;
            throw new RuntimeException('update_worker_start_pending');
        }
        if ($action==='worker'&&in_array($op['phase'],['rolling_back','rollback_activated'],true))
            throw new RuntimeException('update_recovery_in_progress');
        if ($action==='rollback'&&!growthUpdateCanRollback($root,growthConfig($configPath),$op))
            throw new RuntimeException('update_rollback_compatibility_unconfirmed');
        $dir=growthUpdateOperationDir($root,$id);
        $started=$op['worker_started_at']??null;$phase=$op['phase'];
        $launch=growthUpdateQueueLaunch($root,$op,$action);
    } finally {fclose($lock);}
    try {
        if (!function_exists('proc_open')||!function_exists('proc_close'))
            throw new RuntimeException('update_worker_process_unavailable');
        $php=growthGeneratorPhp();
        $probe=tmpfile();
        if (!$probe) throw new RuntimeException('update_tool_diagnostics_unavailable');
        try {
            $process=@proc_open([$php,'-r','exit(PHP_SAPI==="cli"?0:1);'],[0=>['pipe','r'],1=>$probe,2=>$probe],$probePipes,null,growthUpdateProcessEnvironment());
            if (!is_resource($process)) throw new RuntimeException('update_worker_php_unavailable');
            fclose($probePipes[0]);
            if (proc_close($process)!==0) throw new RuntimeException('update_worker_php_unavailable');
        } finally {fclose($probe);}
        $detach=growthUpdateExecutable(growthConfig($configPath),'detach');
        $log=$dir.'/worker.log';
        if (growthUpdateFileAbsent($log)) {
            $mask=umask(0077);
            try {$file=@fopen($log,'xbe');}
            finally {umask($mask);}
            if (is_resource($file)) fclose($file);
        }
        $check=growthGateFile($dir,'worker.log');fclose($check);
        $file=@fopen($log,'abe');
        if (!$file) throw new RuntimeException('update_worker_log_unavailable');
        try {
            $proc=@proc_open([$detach,'--fork',$php,'-d','opcache.enable_cli=0',$root.'/scripts/update.php',
                $configPath,$action,$id,$launch],[0=>['pipe','r'],1=>$file,2=>$file],$pipes,$root,
                growthUpdateProcessEnvironment());
            if (!is_resource($proc)) throw new RuntimeException('update_worker_launch_failed');
            fclose($pipes[0]);
            if (proc_close($proc)!==0) throw new RuntimeException('update_worker_launch_failed');
        } finally {fclose($file);}
    } catch(Throwable $e) {
        // A failed launcher is an observed operation error, not a
        // successful start. Never overwrite a concurrent worker's newer
        // progress or another explicit launch attempt.
        try {
            $lock=growthUpdateLock($root);
            try {
                $current=growthUpdateOperation($root);
                if (($current['id']??null)===$id&&($current['launch_id']??null)===$launch&&
                    ($current['launch_action']??null)===$action&&($current['worker_launch_id']??null)!==$launch&&($current['worker_started_at']??null)===$started&&($current['phase']??null)===$phase)
                    growthUpdateSaveOperation($root,$current,null,growthError($e,'update_worker_launch'));
            } finally {fclose($lock);}
        } catch(Throwable) {} // Preserve the original actionable launch error.
        throw $e;
    }
}

/** Roll back only while the original update's admission marker still
 * fences target writers, and only if actual prior schema remains usable.
 * Never restore the database or overwrite newer business state here. */
function growthUpdateUnapplied(string $root,array $config,array $op): bool {
    if (!in_array($op['phase'],['queued','download','staged','preparing','prepared'],true)&&
        !($op['phase']==='rollback_activated'&&($op['recovery']??null)==='discarded_unapplied')) return false;
    try {
        growthUpdateAssertTargetConfig($config,$op);
        return growthUpdateReadState($root,'installed.json')===$op['before']&&
            growthUpdateInstalled($root,$config)['verified'];
    } catch(Throwable) {return false;}
}
function growthUpdateCanRollback(string $root,array $config,array $op): bool {
    if (growthUpdateTerminal($op)) return false;
    $dir=growthGateDirectory($root);
    if ($dir===null) return false;
    if (!growthGatePending($dir)) return ($op['phase']==='rollback_activated'&&
        growthUpdateTarget($config)===($op['before']['analytics_target']??null))||growthUpdateUnapplied($root,$config,$op);
    try {
        $marker=growthGateReadState($dir,'activation.pending');
        if (($marker['kind']??null)!=='update_release'||($marker['id']??null)!==$op['id']||
            ($marker['target']??null)!==growthUpdateTarget($config)) return false;
        if (growthUpdateUnapplied($root,$config,$op)) return true;
        if (!isset($op['prepared'],$op['target'])) return false;
        growthUpdateAssertTargetConfig($config,$op);
        growthUpdateApplied(growthUpdateSchemaStatus($config,growthUpdateBefore($op)));
        return true;
    } catch(Throwable) {return false;}
}
function growthUpdateRollback(string $root,string $configPath,string $id,?string $launch=null): array {
    if (PHP_SAPI!=='cli') throw new RuntimeException('update_worker_cli_required');
    $lock=growthUpdateLock($root);
    try {
        $op=growthUpdateOperation($root);
        if ($op===null||$op['id']!==$id) throw new RuntimeException('update_operation_not_found');
        growthUpdateAssertLaunch($op,'rollback',$launch);
        if ($op['phase']==='rolled_back') return $op;
        $config=growthConfig($configPath);
        if (!growthUpdateCanRollback($root,$config,$op))
            throw new RuntimeException('update_rollback_compatibility_unconfirmed');
        $dir=growthUpdateOperationDir($root,$id);
        growthUpdateWorkerStarted($root,$op,'rollback',$launch);
        if (growthUpdateUnapplied($root,$config,$op)) {
            $discard=function()use($root,$configPath,&$op) {
                if (!growthUpdateUnapplied($root,growthConfig($configPath),$op))
                    throw new RuntimeException('update_rollback_compatibility_unconfirmed');
                $op['recovery']='discarded_unapplied';
                growthUpdateSaveOperation($root,$op,'rollback_activated');
            };
            if (growthGatePending(growthGateDirectory($root)))
                growthGateMaintenance($root,['kind'=>'update_release','id'=>$id,'target'=>$op['before']['analytics_target']],$discard);
            else {
                growthGateAdmit($root);
                try {$discard();}
                finally {
                    if (is_resource($GLOBALS['growth_runtime_lease']??null)) fclose($GLOBALS['growth_runtime_lease']);
                    unset($GLOBALS['growth_runtime_lease'],$GLOBALS['growth_runtime_serving']);
                }
            }
            growthUpdateSaveOperation($root,$op,'rolled_back');
            growthUpdateCleanStage($dir);
            return $op;
        }
        $before=growthUpdateBefore($op);
        $after=growthReleaseVerifyManifest($op['target']['manifest_raw'],$op['target']['release']);
        $beforePath=$dir.'/before.manifest.json';
        if (growthUpdateFileAbsent($beforePath)) growthUpdateWriteBytes($dir,'before.manifest.json',$op['before']['manifest_raw']);
        if (!growthUpdateFileMatches($beforePath,['size'=>strlen($op['before']['manifest_raw']),
            'sha256'=>$op['before']['manifest_sha256']])) throw new RuntimeException('update_recovery_manifest_unavailable');
        try {
            if ($op['phase']!=='rollback_activated'||growthGatePending(growthGateDirectory($root))) {
                $identity=['kind'=>'update_release','id'=>$id,'target'=>$op['before']['analytics_target']];
                growthGateMaintenance($root,$identity,function()use($root,$configPath,&$op,$dir,$before,$after) {
                    $config=growthConfig($configPath);
                    if (!growthUpdateCanRollback($root,$config,$op))
                        throw new RuntimeException('update_rollback_compatibility_unconfirmed');
                    $op['rollback_generation']??=bin2hex(random_bytes(16));
                    growthUpdateSaveOperation($root,$op,'rolling_back');
                    growthUpdateTransitionManaged($root,$before,$after,$dir.'/stage',$dir.'/previous',$op['prepared'],true);
                    growthUpdatePublishServing($root,$after,$before,$op['rollback_generation']);
                    growthUpdateWriteState(growthGateDirectory($root),'installed.json',$op['before']);
                    growthUpdateSaveOperation($root,$op,'rollback_activated');
                });
            }
            $r=growthUpdateTargetCall($root,$root,$configPath,$beforePath,$before,'verify');
            if (($r['serving']['generation']??null)!==$op['rollback_generation'])
                throw new RuntimeException('update_target_serving_unverified');
            $op['rollback_cli_verified']=['at'=>gmdate('c'),'serving'=>$r['serving']];
            growthUpdateSaveOperation($root,$op,'rolled_back');
            growthUpdateCleanStage($dir);
            return $op;
        } catch(Throwable $e) {
            growthUpdateSaveOperation($root,$op,null,growthError($e,$op['phase']));throw $e;
        }
    } finally {fclose($lock);}
}
/** Actual authenticated HTTP execution in the admitting SAPI is evidence
 * beyond a filesystem digest or CLI cache check. The caller already passed
 * normal admission and authentication. Read-only shared dispatcher health
 * is checked by the caller; no financial/delivery operations are triggered. */
function growthUpdateRecordWeb(string $root,array $config,string $transport): void {
    if (PHP_SAPI==='cli'||!in_array($transport,['owner','api'],true)||
        !is_resource($GLOBALS['growth_runtime_lease']??null)) return;
    $op=growthUpdateOperation($root);
    if ($op===null||$op['phase']!=='awaiting_web') return;
    try {$lock=growthUpdateLock($root);}
    catch(RuntimeException $e) {if ($e->getMessage()==='update_worker_active') return;throw $e;}
    try {
        $op=growthUpdateOperation($root);
        if ($op===null||$op['phase']!=='awaiting_web') return;
        try {
            growthUpdateAssertTargetConfig($config,$op);
            $serving=$GLOBALS['growth_runtime_serving']??null;
            $m=growthReleaseVerifyManifest($op['target']['manifest_raw'],$op['target']['release']);
            if (($serving['generation']??null)!==$op['generation']||
                ($serving['runtime_sha256']??null)!==$m['runtime_sha256']||
                growthUpdateReadState($root,'installed.json')!==growthUpdateInstalledRecord($op)||
                !growthUpdateInstalled($root,$config)['verified'])
                throw new RuntimeException('update_target_serving_unverified');
            $op['web_verified']=['at'=>gmdate('c'),'transport'=>$transport,'sapi'=>PHP_SAPI,'serving'=>$serving];
            growthUpdateSaveOperation($root,$op,'complete');
            growthUpdateCleanCompleted($root,$op,growthUpdateOperationDir($root,$op['id']));
        } catch(Throwable $e) {growthUpdateSaveOperation($root,$op,null,growthError($e,$op['phase']));}
    } finally {fclose($lock);}
}
