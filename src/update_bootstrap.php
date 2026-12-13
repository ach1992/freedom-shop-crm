<?php
declare(strict_types=1);

require_once __DIR__.'/update_operation.php';

/** One-time, trusted LOCAL adoption transition. The operator must already
 * have drained the legacy ingress, scheduled jobs and all child writers;
 * legacy code does not honor the new gate. Do not start/stop host services.
 * Execute only the independently verified target runtime, not old code.
 * Reuse the managed-byte, recovery, migration and installed identity rules. */
function growthUpdateBootstrap(string $root,string $configPath,string $previousRaw,string $previousSha,
    string $targetRaw,string $targetSha,string $archive): array {
    if (PHP_SAPI!=='cli') throw new RuntimeException('update_local_adoption_required');
    $source=dirname(__DIR__);
    if (realpath($root)!==$root||$source===$root||str_starts_with($source,$root.'/'))
        throw new RuntimeException('update_bootstrap_external_source_required');
    $before=growthUpdatePredecessorManifest($previousRaw,$previousSha);
    $after=growthUpdateManifest($targetRaw,$targetSha);
    if (!growthUpdateVerifyTree($source,$after)['verified'])
        throw new RuntimeException('update_target_tree_unverified');
    growthUpdateMigrationLineage($before,$after);
    $configDigest=growthUpdateConfigDigest($configPath);
    $config=growthConfig($configPath);
    if (growthUpdateConfigDigest($configPath)!==$configDigest)
        throw new RuntimeException('update_config_changed_during_preflight');
    $identity=['kind'=>'legacy_bootstrap','target'=>growthUpdateTarget($config),
        'predecessor_sha256'=>$previousSha,'manifest_sha256'=>$targetSha];
    $journal=growthUpdateReadState($root,'bootstrap.json');
    if ($journal!==null&&($journal['identity']??null)!==$identity)
        throw new RuntimeException('update_bootstrap_identity_conflict');
    $installed=growthUpdateReadState($root,'installed.json');
    if ($installed!==null) {
        if ($journal===null||($installed['manifest_sha256']??null)!==$targetSha||
            ($installed['analytics_target']??null)!==$identity['target']||($installed['provenance']??null)!=='manual')
            throw new RuntimeException('update_installation_already_adopted');
        if (($journal['phase']??null)==='activated'&&!growthGatePending(growthGateDirectory($root))) {
            $result=growthUpdateInstalled($root,$config);
            if (!$result['verified']) throw new RuntimeException('update_installed_identity_unconfirmed');
            growthUpdateDispose(growthGateDirectory($root).'/bootstrap/stage');
            return ['installed'=>$result,'bootstrap'=>['phase'=>'activated','predecessor_commit'=>$before['commit']]];
        }
    }
    if ($journal===null||!isset($journal['prepared'])) {
        if (!growthUpdateVerifyTree($root,$before)['verified'])
            throw new RuntimeException('update_predecessor_files_changed');
    }
    // Before touching the installed root, validate the archive and actual
    // target schema/source dependencies, not the predecessor's executable.
    $zip=growthUpdateOpenArchive($archive,$after);$zip->close();
    growthUpdateSchemaStatus($config,$after);
    growthUpdateNativePreflight($config);
    if (growthUpdateConfigDigest($configPath)!==$configDigest)
        throw new RuntimeException('update_config_changed_during_preflight');
    $result=growthGateMaintenance($root,$identity,function()use($root,$configPath,$configDigest,$before,$after,
        $previousRaw,$previousSha,$targetRaw,$targetSha,$archive,$identity) {
        $gate=growthGateDirectory($root);
        $journal=growthGateReadState($gate,'bootstrap.json');
        if ($journal!==null&&($journal['identity']??null)!==$identity)
            throw new RuntimeException('update_bootstrap_identity_conflict');
        $installed=growthUpdateReadState($root,'installed.json');
        if ($installed!==null&&($journal===null||($installed['manifest_sha256']??null)!==$targetSha||
            ($installed['analytics_target']??null)!==$identity['target']||($installed['provenance']??null)!=='manual'))
            throw new RuntimeException('update_installation_already_adopted');
        $config=growthConfig($configPath);
        if (growthUpdateTarget($config)!==$identity['target']||growthUpdateConfigDigest($configPath)!==$configDigest)
            throw new RuntimeException('update_config_changed_during_activation');
        $journal??=['format_version'=>1,'identity'=>$identity,'phase'=>'preparing',
            'generation'=>bin2hex(random_bytes(16)),'predecessor_manifest'=>$previousRaw,'target_manifest'=>$targetRaw,
            'created_at'=>gmdate('c')];
        $save=function(string $phase,?array $error=null)use($gate,&$journal) {
            $journal['phase']=$phase;$journal['error']=$error;$journal['updated_at']=gmdate('c');
            growthUpdateWriteState($gate,'bootstrap.json',$journal);
        };
        $dir=growthUpdateDir($gate,'bootstrap');
        try {
            if (!isset($journal['prepared'])) {
                $save('preparing');
                growthUpdateDispose($dir.'/stage');
                $stage=growthUpdateDir($dir,'stage');
                growthUpdateStage($archive,$after,$stage);
                $backup=growthUpdateDir($dir,'previous');
                $journal['prepared']=growthUpdatePrepareManaged($root,$before,$after,$stage,$backup);
                $save('prepared');
            }
            $stage=$dir.'/stage';$backup=$dir.'/previous';
            if (!growthUpdateVerifyTree($backup,$before)['verified']||!growthUpdateVerifyTree($stage,$after)['verified'])
                throw new RuntimeException('update_recovery_verification_failed');
            // Observe actual migration status. Preserve the same pre-mutation
            // recovery point across implicit DDL commits and re-entry.
            $status=growthUpdateSchemaStatus($config,$after);
            if (!isset($journal['database_backup'])&&
                array_filter($status,fn($item)=>$item['state']!=='applied')) {
                if (in_array($journal['phase'],['migrating','activating','activated'],true))
                    throw new RuntimeException('update_backup_verification_failed');
                $recovery=growthUpdateDir($dir,'recovery');
                $journal['database_backup']=growthUpdateDatabaseBackup($root,$config,$recovery);
                $save('prepared');
            }
            if (isset($journal['database_backup']))
                growthUpdateVerifyDatabaseBackup($config,$dir.'/recovery',$journal['database_backup']);
            if (growthUpdateConfigDigest($configPath)!==$configDigest)
                throw new RuntimeException('update_config_changed_during_activation');
            $save('migrating');
            growthUpdateApplied(growthUpdateSchemaStatus($config,$after,true));
            $save('activating');
            growthUpdateTransitionManaged($root,$before,$after,$stage,$backup,$journal['prepared']);
            if (growthUpdateConfigDigest($configPath)!==$configDigest)
                throw new RuntimeException('update_config_changed_during_activation');
            growthUpdatePublishServing($root,$before,$after,$journal['generation']);
            if ($installed===null) $result=growthUpdateRecordInstalled($root,$config,$after,$targetRaw,$targetSha,null);
            else {
                $result=growthUpdateInstalled($root,$config);
                if (!$result['verified']) throw new RuntimeException('update_installed_identity_unconfirmed');
            }
            $save('activated');
            return ['installed'=>$result,'bootstrap'=>['phase'=>'activated','predecessor_commit'=>$before['commit']]];
        } catch(Throwable $e) {
            $save($journal['phase'],growthError($e,$journal['phase']));
            throw $e;
        }
    });
    growthUpdateDispose(growthGateDirectory($root).'/bootstrap/stage');
    return $result;
}
