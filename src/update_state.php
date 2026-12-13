<?php
declare(strict_types=1);

if (!function_exists('growthGateDirectory')) require_once __DIR__.'/runtime_gate.php';
require_once __DIR__.'/schema_migrations.php';
require_once __DIR__.'/update_releases.php';

/** Installation-local updater metadata. The existing private runtime gate
 * owns the storage boundary; status never creates or adopts anything. */
function growthUpdateReadState(string $root,string $name): ?array {
    $dir=growthGateDirectory($root);
    if ($dir===null) return null;
    return growthGateReadState($dir,$name);
}
function growthUpdateWriteState(string $dir,string $name,array $value): void {
    growthUpdateWriteBytes($dir,$name,growthJson($value));
}
function growthUpdateWriteBytes(string $dir,string $name,string $bytes): void {
    // Only trusted internal names; reject inconsistent existing metadata.
    $path=$dir.'/'.$name;clearstatcache(true,$path);
    if (@lstat($path)!==false) { $old=growthGateFile($dir,$name);fclose($old); }
    $mask=umask(0077);
    try {
        $temp=tempnam($dir,'update-state-');
        if ($temp===false||dirname($temp)!==$dir) throw new RuntimeException('update_state_write_failed');
        try {
            $fp=@fopen($temp,'wbe');
            if (!$fp) throw new RuntimeException('update_state_write_failed');
            try {
                if (fwrite($fp,$bytes)!==strlen($bytes)||!fflush($fp)||!fsync($fp))
                    throw new RuntimeException('update_state_write_failed');
            } finally {fclose($fp);}
            if (!rename($temp,$path)) throw new RuntimeException('update_state_write_failed');
            growthGateSyncDirectory($dir);
        } finally {if (is_file($temp)) @unlink($temp);}
    } finally {umask($mask);}
}
/** Publish a new serving generation only after the exact target managed
 * tree is present under exclusive drain. The durable update operation must
 * allocate and retain this generation before calling. No global cache reset. */
function growthUpdatePublishServing(string $root,array $before,array $after,string $generation): array {
    if (($GLOBALS['growth_runtime_maintenance_root']??null)!==$root)
        throw new RuntimeException('update_managed_drain_required');
    if (!preg_match('/^[a-f0-9]{32}$/D',$generation)||!growthUpdateDigest($after['runtime_sha256']??null))
        throw new RuntimeException('update_serving_generation_invalid');
    if (!growthUpdateVerifyTree($root,$after)['verified'])
        throw new RuntimeException('update_managed_verification_failed');
    $dir=growthGateDirectory($root);
    $members=array_values(array_filter(array_unique(array_merge(array_keys($before['members']),array_keys($after['members']))),
        fn($name)=>str_ends_with($name,'.php')));
    sort($members,SORT_STRING);
    $state=['format_version'=>1,'generation'=>$generation,'runtime_sha256'=>$after['runtime_sha256'],'php_members'=>$members];
    $previous=growthGateServingMetadata($dir);
    if ($previous!==null&&$previous['generation']===$generation&&$previous!==$state)
        throw new RuntimeException('update_serving_generation_conflict');
    $name='serving-'.$generation.'.php';$marker=$dir.'/'.$name;
    clearstatcache(true,$marker);
    if (@lstat($marker)===false) {
        $temp=tempnam($dir,'serving-temp-');
        if ($temp===false||dirname($temp)!==$dir) throw new RuntimeException('update_serving_marker_failed');
        try {
            $fp=@fopen($temp,'wbe');
            if (!$fp) throw new RuntimeException('update_serving_marker_failed');
            try {
                if (!chmod($temp,0600)||fwrite($fp,GROWTH_SERVING_SENTINEL)!==strlen(GROWTH_SERVING_SENTINEL)||
                    !fflush($fp)||!fsync($fp)) throw new RuntimeException('update_serving_marker_failed');
            } finally {fclose($fp);}
            if (!rename($temp,$marker)) throw new RuntimeException('update_serving_marker_failed');
            growthGateSyncDirectory($dir);
        } finally {if (is_file($temp)) @unlink($temp);}
    }
    $fp=growthGateFile($dir,$name);
    try {if (stream_get_contents($fp)!==GROWTH_SERVING_SENTINEL)
        throw new RuntimeException('update_serving_marker_failed');}
    finally {fclose($fp);}
    if ($previous!==$state) growthUpdateWriteState($dir,'serving.json',$state);
    if (growthGateServingMetadata($dir)!==$state) throw new RuntimeException('update_serving_state_unconfirmed');
    return $state;
}
function growthUpdateTarget(array $config): string {
    $c=$config['analytics'];return hash('sha256',growthJson([$c['host'],$c['port']??null,$c['socket']??null,$c['database']]));
}
/** Qualify actual read-only Native source contracts using the target
 * compiler and source schema, not a version allowlist. */
function growthUpdateNativePreflight(array $config): void {
    require_once __DIR__.'/native_source.php';
    foreach ($config['instances'] as $key=>$instance) {
        $source=growthConnect($instance['source']);
        try {
            $source->query('START TRANSACTION READ ONLY');
            $now=(int)growthOne($source,'SELECT UNIX_TIMESTAMP() AS epoch')['epoch'];
            $bundle=growthBundle('generate_lifecycle_review_sql.php',$instance['native_root'],$now);
            growthSchemaIdentity($source,$bundle['queries']);
            foreach ($bundle['queries'] as $sql) {
                if (!is_string($sql)) throw new RuntimeException('update_native_query_invalid');
                $plan=$source->query('EXPLAIN '.$sql);
                $plan->free();
            }
            growthNativeIdentity([$bundle],$instance['native_root']);
        } finally {$source->close();}
    }
}
function growthUpdateSchemaStatus(array $config,array $manifest,bool $apply=false): array {
    foreach ($config['instances'] as $key=>$instance) growthValidateInstance((string)$key,$instance,$config['analytics']);
    $expected=[];
    foreach (growthSchemaMigrations() as $id=>$migration) $expected[$id]=hash('sha256',growthJson($migration));
    $actual=$manifest['migrations'];ksort($expected,SORT_STRING);ksort($actual,SORT_STRING);
    if ($expected!==$actual) throw new RuntimeException('update_runtime_migration_identity_mismatch');
    $db=growthConnect($config['analytics']);
    try {return $apply?growthSchemaMigrate($db):growthSchemaMigrationStatus($db);}
    finally {$db->close();}
}
function growthUpdateSchema(array $config,array $manifest,bool $record=false): array {
    $status=growthUpdateSchemaStatus($config,$manifest);
    foreach ($status as $step) if ($step['state']==='pending') throw new RuntimeException('update_installed_schema_not_ready');
    return $record?growthUpdateSchemaStatus($config,$manifest,true):$status;
}
function growthUpdateInstalled(string $root,array $config): array {
    $state=growthUpdateReadState($root,'installed.json');
    if ($state===null) return ['state'=>'unadopted','version'=>null,'commit'=>null,
        'verified'=>false,'message'=>'No verified installation identity has been adopted.'];
    if (($state['format_version']??null)!==1||!in_array($state['provenance']??null,['manual','official'],true)||
        !is_string($state['manifest_raw']??null)||!growthUpdateDigest($state['manifest_sha256']??null))
        throw new RuntimeException('update_installed_state_invalid');
    $m=growthUpdateManifest($state['manifest_raw'],$state['manifest_sha256']);
    $tree=growthUpdateVerifyTree($root,$m);
    $result=['state'=>'unverified','provenance'=>$state['provenance'],'version'=>$state['provenance']==='official'?$m['version']:null,
        'commit'=>$m['commit'],'tree'=>$m['tree'],'runtime_sha256'=>$m['runtime_sha256'],
        'verified'=>false,'files'=>$tree,'adopted_at'=>$state['adopted_at']??null];
    if ($state['provenance']==='official') {
        $release=$state['release']??null;
        if (!is_array($release)||($release['repository_id']??null)!==1494598954||
            ($release['version']??null)!==$m['version']||($release['commit']??null)!==$m['commit']||
            ($release['tree']??null)!==$m['tree']||($release['assets']['manifest']['sha256']??null)!==$state['manifest_sha256'])
            throw new RuntimeException('update_installed_state_invalid');
        $result['release_id']=$release['release_id'];
    }
    if (!$tree['verified']) return $result+['error'=>['code'=>'update_installed_files_changed']];
    if (($state['analytics_target']??null)!==growthUpdateTarget($config))
        return $result+['error'=>['code'=>'update_installed_database_changed']];
    try {
        $status=growthUpdateSchema($config,$m);
        foreach ($status as $item) if ($item['state']!=='applied')
            throw new RuntimeException('update_installed_schema_unrecorded');
        $result['schema']=$status;$result['state']='verified';$result['verified']=true;
    } catch(Throwable $e) {$result['error']=growthError($e,'installed_schema');}
    return $result;
}
function growthUpdateAssertAdoptionIdentity(string $root,array $config,string $sha,?array $release): ?array {
    $previous=growthUpdateReadState($root,'installed.json');
    if ($previous!==null) {
        $same=($previous['manifest_sha256']??null)===$sha&&
            ($previous['analytics_target']??null)===growthUpdateTarget($config);
        $promotion=($previous['provenance']??null)==='manual'&&$release!==null;
        if (!$same||(!$promotion&&($previous['release']??null)!==$release))
            throw new RuntimeException('update_installation_already_adopted');
    }
    return $previous;
}
function growthUpdateRecordInstalled(string $root,array $config,array $manifest,string $raw,string $sha,?array $release): array {
    if (($GLOBALS['growth_runtime_maintenance_root']??null)!==$root)
        throw new RuntimeException('update_managed_drain_required');
    if (!growthUpdateVerifyTree($root,$manifest)['verified'])
        throw new RuntimeException('update_installed_files_changed');
    growthUpdateSchema($config,$manifest,true);
    growthUpdateWriteState(growthGateDirectory($root),'installed.json',['format_version'=>1,
        'provenance'=>$release===null?'manual':'official','manifest_raw'=>$raw,'manifest_sha256'=>$sha,
        'release'=>$release,'analytics_target'=>growthUpdateTarget($config),'adopted_at'=>gmdate('c')]);
    $installed=growthUpdateInstalled($root,$config);
    if (!$installed['verified']) throw new RuntimeException('update_installed_identity_unconfirmed');
    return $installed;
}
/** Explicit local bootstrap/adoption after the Owner has quiesced a
 * previously unadopted installation. Verify before creating the gate,
 * then repeat under exclusive drain. No published version is invented. */
function growthUpdateAdopt(string $root,array $config,string $raw,string $sha,?array $release=null): array {
    if (PHP_SAPI!=='cli') throw new RuntimeException('update_local_adoption_required');
    $m=$release===null?growthUpdateManifest($raw,$sha):growthReleaseVerifyManifest($raw,$release);
    if (!hash_equals($sha,hash('sha256',$raw))) throw new RuntimeException('release_manifest_digest_mismatch');
    if (!growthUpdateVerifyTree($root,$m)['verified']) throw new RuntimeException('update_installed_files_changed');
    growthUpdateSchema($config,$m);
    growthUpdateAssertAdoptionIdentity($root,$config,$sha,$release);
    $identity=['kind'=>'update_adoption','target'=>growthUpdateTarget($config),'manifest_sha256'=>$sha,
        'release_id'=>$release['release_id']??null];
    return growthGateMaintenance($root,$identity,function()use($root,$config,$m,$raw,$sha,$release) {
        if (!growthUpdateVerifyTree($root,$m)['verified']) throw new RuntimeException('update_installed_files_changed');
        $previous=growthUpdateAssertAdoptionIdentity($root,$config,$sha,$release);
        $dir=growthGateDirectory($root);
        $serving=growthGateServingMetadata($dir);
        if ($serving===null||$serving['runtime_sha256']!==$m['runtime_sha256'])
            growthUpdatePublishServing($root,$m,$m,bin2hex(random_bytes(16)));
        if ($previous!==null) {
            $installed=growthUpdateInstalled($root,$config);
            if (!$installed['verified']) throw new RuntimeException('update_installed_identity_unconfirmed');
            if ($previous['provenance']==='official'||$release===null) return $installed;
            // Explicit promotion only after official identity and the same
            // installed bytes/schema are verified; never invent a release.
        }
        return growthUpdateRecordInstalled($root,$config,$m,$raw,$sha,$release);
    });
}
/** Resolve an explicitly selected public Stable release before entering
 * the adoption gate. Installed bytes are independently checked, so there
 * is no reason to download a duplicate archive for adoption. */
function growthUpdateAdoptOfficial(string $root,array $config,int $id): array {
    if (PHP_SAPI!=='cli') throw new RuntimeException('update_local_adoption_required');
    $base=$root.'/config';
    if (realpath($base)!==$base||!is_dir($base)) throw new RuntimeException('update_adoption_storage_unavailable');
    $dir=$base.'/.crm-adoption-'.bin2hex(random_bytes(16));
    if (!mkdir($dir,0700)) throw new RuntimeException('update_adoption_storage_unavailable');
    try {
        $fetched=growthReleaseFetch($id,$dir,false);
        return growthUpdateAdopt($root,$config,$fetched['manifest_raw'],
            $fetched['release']['assets']['manifest']['sha256'],$fetched['release']);
    } finally {
        // This exclusively created private directory belongs to this
        // adoption attempt; only the fetched regular assets are disposable.
        $names=scandir($dir);
        if (is_array($names)) foreach ($names as $name) {
            if ($name==='.'||$name==='..') continue;
            $path=$dir.'/'.$name;$st=@lstat($path);
            if ($st&&($st['mode']&0170000)===0100000&&$st['nlink']===1) @unlink($path);
        }
        @rmdir($dir);
    }
}
function growthUpdateCheck(string $root,array $config): array {
    $installed=growthUpdateInstalled($root,$config);
    $row=growthReleaseCatalog($installed['version']);
    $available=null;
    if ($row!==null) {
        $pin=growthReleaseResolve($row['id']);
        if ($pin['version']!==$row['tag_name']||$pin['published_at']!==$row['published_at'])
            throw new RuntimeException('release_identity_changed');
        $available=['version'=>$pin['version'],'release_id'=>$pin['release_id'],'published_at'=>$pin['published_at'],
            'notes'=>is_string($row['body']??null)?$row['body']:'',
            'selection_sha256'=>hash('sha256',growthJson($pin))];
    }
    return ['ok'=>true,'installed'=>$installed,'available'=>$available];
}
