<?php
declare(strict_types=1);

/** Execute only from a verified target tree in its own PHP process.
 * This is not an HTTP entrypoint or a second update engine. */
if (PHP_SAPI!=='cli') {http_response_code(404);exit(1);}
ini_set('display_errors','stderr');
require_once __DIR__.'/update_state.php';
require_once __DIR__.'/application.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$lease=null;$mode='input';
try {
    if ($argc!==9||!in_array($argv[5],['inspect','schema','migrate','verify'],true))
        throw new RuntimeException('update_target_arguments_invalid');
    [$program,$root,$configPath,$manifestPath,$sha,$mode,$operationId,$expectedTarget,$configDigest]=$argv;
    $raw=file_get_contents($manifestPath);
    if (!is_string($raw)) throw new RuntimeException('release_manifest_unavailable');
    $manifest=growthUpdateManifest($raw,$sha);
    $target=dirname(__DIR__);
    if (!growthUpdateVerifyTree($target,$manifest)['verified'])
        throw new RuntimeException('update_target_tree_unverified');
    if (!growthUpdateDigest($configDigest)||!hash_equals($configDigest,(string)hash_file('sha256',$configPath)))
        throw new RuntimeException('update_config_changed_during_activation');
    $config=growthConfig($configPath);
    if (!growthUpdateDigest($expectedTarget)||growthUpdateTarget($config)!==$expectedTarget||
        !hash_equals($configDigest,(string)hash_file('sha256',$configPath)))
        throw new RuntimeException('update_installed_database_changed');
    if ($mode==='migrate') {
        $gate=growthGateDirectory($root);
        if ($gate===null||!growthGatePending($gate))
            throw new RuntimeException('update_target_drain_required');
        $marker=growthGateReadState($gate,'activation.pending');
        if (($marker['kind']??null)!=='update_release'||($marker['id']??null)!==$operationId||
            ($marker['target']??null)!==$expectedTarget)
            throw new RuntimeException('update_target_drain_required');
        $expected=growthGateFile($gate,'activation.lock');
        try {$lease=growthGateInheritedLease($expected,'WRITE');}
        finally {fclose($expected);}
    } elseif ($mode==='verify') {
        if ($target!==$root) throw new RuntimeException('update_target_tree_unverified');
        growthGateAdmit($root);
    }
    // Check the selected release's actual schema definitions and registered
    // independent CRM database. Never run DDL against Native.
    $schema=growthUpdateSchemaStatus($config,$manifest,$mode==='migrate');
    if ($mode==='inspect') {
        // Use existing Native compiler/schema contracts with a read-only
        // source connection, rather than requiring a named Native version.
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
    $result=['ok'=>true,'schema'=>$schema,'runtime_sha256'=>$manifest['runtime_sha256']];
    if ($mode==='verify') {
        foreach ($schema as $item) if ($item['state']!=='applied')
            throw new RuntimeException('update_target_schema_unverified');
        $status=growthRun($config,'status');
        if (!$status['ok']) throw new RuntimeException('update_target_status_unavailable');
        $serving=$GLOBALS['growth_runtime_serving']??null;
        if (($serving['runtime_sha256']??null)!==$manifest['runtime_sha256'])
            throw new RuntimeException('update_target_serving_unverified');
        $result['serving']=$serving;
    }
} catch(Throwable $e) {$result=['ok'=>false,'error'=>growthError($e,'target_'.$mode)];}
finally {if (is_resource($lease)) fclose($lease);}
echo growthJson($result).PHP_EOL;
exit($result['ok']?0:1);
