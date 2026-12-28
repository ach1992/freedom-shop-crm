<?php
declare(strict_types=1);

// Web SAPIs expose their own executable as PHP_BINARY, not the CLI.
// Use the matching installation's CLI for the isolated native imports.
function growthGeneratorPhp(): string {
    if (!function_exists('proc_open') || !function_exists('proc_close'))
        throw new RuntimeException('native_generator_process_unavailable');
    // The installed executable is a trusted runtime path. Do not stat it
    // through open_basedir: that policy governs file access, not process
    // execution. proc_open/child exit reports actual launch failures.
    return PHP_SAPI==='cli'?PHP_BINARY:PHP_BINDIR.'/php';
}

function growthNativeInvoke(string $script,string $root,int $cutoff,string $report='lifecycle',?array $cohortDays=null,?array $privateInput=null,bool $preserveResultObjects=false): array {
    if (!is_dir($root) || !is_readable($root.'/src/Customers/Audience.php'))
        throw new RuntimeException('native_source_unavailable');
    // Resolve process capability before evaluating the proc_open call.
    // Disabled functions may be undefined in PHP; retain the shared diagnostic.
    $php=growthGeneratorPhp();
    $stderr=tmpfile();
    if ($stderr===false) throw new RuntimeException('generator_diagnostics_unavailable');
    $pipes=[];
    try {
        // Separate processes keep native global functions isolated for each
        // installation. No private config or passwords enter their environment.
        $descriptors=[0=>['pipe','r'],1=>['pipe','w'],2=>$stderr];
        $lease=$GLOBALS['growth_runtime_lease']??null;$gateEnv=[];
        if (is_resource($lease)) {$descriptors[3]=$lease;$gateEnv=['GROWTH_ACTIVATION_FD'=>'3'];}
        $process=proc_open([$php,'-d','display_errors=stderr',__DIR__.'/../scripts/'.$script,(string)$cutoff],
            $descriptors,$pipes,$root,
            ['PATH'=>getenv('PATH')?:'/usr/bin:/bin','ACH_ANALYTICS_FORMAT'=>'queries','ACH_ANALYTICS_ASOF'=>(string)$cutoff,'ACH_ANALYTICS_REPORT'=>$report]+$gateEnv+($cohortDays===null?[]:['ACH_ANALYTICS_COHORT_DAYS'=>implode(',',$cohortDays)]));
        if (!is_resource($process)) throw new RuntimeException('generator_start_failed');
        try {
            try {
                if ($privateInput!==null) {
                    $data=growthJson($privateInput);$written=0;$length=strlen($data);
                    while ($written<$length) {
                        $n=@fwrite($pipes[0],substr($data,$written));
                        if ($n===false||$n===0) throw new RuntimeException('generator_input_write_failed');
                        $written+=$n;
                    }
                }
            } finally {fclose($pipes[0]);}
            $output=stream_get_contents($pipes[1]);
        } finally {fclose($pipes[1]);$exit=proc_close($process);}
        if ($exit!==0 || $output===false) {
            $details=$output===false?null:json_decode($output,true);
            $diagnostic=[];
            if (is_array($details['error']??null)) {
                $e=$details['error'];
                if (is_string($e['code']??null) && preg_match('/^[a-z][a-z0-9_]*$/D',$e['code']))
                    $diagnostic['code']=$e['code'];
                if (is_string($e['file']??null) && preg_match('/^[a-zA-Z0-9_.-]+\.php$/D',$e['file']))
                    $diagnostic['file']=$e['file'];
                if (is_int($e['line']??null)) $diagnostic['line']=$e['line'];
            }
            throw new GrowthGeneratorFailure($exit,$diagnostic);
        }
        // The API operation result carries typed JSON objects (including
        // empty objects). Preserve their shape across this process boundary.
        // Query compiler consumers retain their established associative contract.
        $result=json_decode($output,!$preserveResultObjects,512,JSON_THROW_ON_ERROR);
        if ($preserveResultObjects && $result instanceof stdClass) return get_object_vars($result);
        if (!$preserveResultObjects && is_array($result)) return $result;
        throw new RuntimeException('invalid_native_result');
    } finally {fclose($stderr);}
}

function growthBundle(string $script,string $root,int $cutoff,string $report='lifecycle',?array $cohortDays=null,?array $privateInput=null): array {
    $bundle=growthNativeInvoke($script,$root,$cutoff,$report,$cohortDays,$privateInput);
    if (!is_array($bundle['queries']??null) || !$bundle['queries'] ||
        !is_array($bundle['native_files']??null) || !$bundle['native_files'])
        throw new RuntimeException('invalid_native_query_bundle');
    return $bundle;
}

/** Called only in the isolated Native process with its actual source connection.
 * Inspect the released owner and its own storage readiness, not version labels.
 */
function growthNativeRewardSupport(mysqli $db): string {
    if (!is_file(getcwd().'/src/Finance/ServiceRewards.php')||
        !function_exists('achbotBenefitPatternMetrics')) return 'unsupported';
    return function_exists('achbotDiscountStorageReady')&&achbotDiscountStorageReady($db)?'supported':'unavailable';
}
function growthNativeRequireReward(mysqli $db,string $mode): void {
    if ($mode!=='reward') return;
    $support=growthNativeRewardSupport($db);
    if ($support!=='supported') throw new DomainException('service_rewards_'.$support);
}

/** Evidence for the files actually loaded by this report. Never a usage gate. */
function growthNativeReference(string $digest,string $scope='lifecycle'): string {
    $path=__DIR__.'/native_reference.json';
    if (!is_file($path)) return 'release_reference_unavailable';
    $raw=@file_get_contents($path);
    $ref=is_string($raw)?json_decode($raw,true):null;
    $expected=$ref['digests'][$scope]??null;
    if (!is_string($expected)||!preg_match('/^[a-f0-9]{64}$/D',$expected)||
        !is_string($ref['commit']??null)||!preg_match('/^[a-f0-9]{40}$/D',$ref['commit']))
        return 'release_reference_unavailable';
    return $digest===$expected?'matches_release_reference':'changed_from_release_reference';
}

function growthNativeIdentity(array $bundles,string $root): array {
    $files=[];
    foreach ($bundles as $bundle) foreach ($bundle['native_files'] as $path=>$digest) {
        if (isset($files[$path]) && $files[$path]!==$digest)
            throw new RuntimeException('native_source_changed_during_refresh');
        $files[$path]=$digest;
    }
    ksort($files);
    foreach ($files as $path=>$digest)
        if (!is_file($root.'/'.$path) || hash_file('sha256',$root.'/'.$path)!==$digest)
            throw new RuntimeException('native_source_changed_during_refresh');
    return ['sha256'=>hash('sha256',growthJson($files)),'files'=>$files];
}

function growthSchemaIdentity(mysqli $source,array $queries,bool $requiresUsers=true): array {
    // Native SQL references plain table names (CTEs also appear as FROM/JOIN
    // names). Intersect actual visible tables with those references; the
    // queries themselves reject missing columns/tables. Require consistent
    // snapshot semantics for the referenced physical tables.
    $names=[];
    foreach ($queries as $query) {
        preg_match_all('/\b(?:FROM|JOIN)\s+([a-zA-Z_][a-zA-Z0-9_]*)\b/i',$query,$matches);
        foreach ($matches[1] as $name) $names[strtolower($name)]=true;
    }
    $tables=growthRows($source,"SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME");
    $referenced=[];
    foreach ($tables as $table) {
        if (!isset($names[strtolower($table['TABLE_NAME'])])) continue;
        if (strcasecmp((string)$table['ENGINE'],'InnoDB')!==0)
            throw new RuntimeException('source_snapshot_engine_unqualified');
        $referenced[$table['TABLE_NAME']]=$table['ENGINE'];
    }
    if ($requiresUsers&&!isset($referenced['users'])) throw new RuntimeException('source_users_table_unavailable');
    $columns=growthRows($source,"SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,CHARACTER_SET_NAME,COLLATION_NAME,EXTRA,GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,ORDINAL_POSITION");
    $columns=array_values(array_filter($columns,fn($r)=>isset($referenced[$r['TABLE_NAME']])));
    return ['sha256'=>hash('sha256',growthJson([$referenced,$columns])),'tables'=>array_keys($referenced)];
}

function growthExtract(array $instance,string &$stage): array {
    $stage='source_connect';
    $source=growthConnect($instance['source']);
    try {
        $stage='source_snapshot';
        $source->query("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        $source->query("SET SESSION optimizer_switch='derived_merge=off,split_materialized=off'");
        // Preserve existing generator defaults; larger compatible instances
        // may select another budget (0 disables MariaDB statement timing).
        $source->query("SET SESSION max_statement_time=".($instance['lifecycle_timeout_seconds']??20));
        $source->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $meta=growthOne($source,"SELECT UNIX_TIMESTAMP() AS cutoff, @@session.time_zone AS session_time_zone, VERSION() AS server_version");
        $cutoff=growthUInt($meta['cutoff']);
        $stage='compile_lifecycle';
        $root=realpath($instance['native_root']);
        if ($root===false) throw new RuntimeException('native_source_unavailable');
        $life=growthBundle('generate_lifecycle_review_sql.php',$root,$cutoff);
        $stage='compile_segments';
        $segments=growthBundle('generate_native_segment_preview.php',$root,$cutoff);
        $native=growthNativeIdentity([$life,$segments],$root);
        $queries=$life['queries']+$segments['queries'];
        $stage='source_schema';
        $schema=growthSchemaIdentity($source,$queries);
        $stage='lifecycle';
        $inventory=growthOne($source,'SELECT COUNT(*) AS users,COUNT(DISTINCT userid) AS distinct_users FROM users');
        $lifecycle=growthLifecycle(growthRows($source,$life['queries']['lifecycle']),$inventory);
        $source->query('SET SESSION max_statement_time='.($instance['segment_timeout_seconds']??8));
        $counts=[];
        foreach ($segments['queries'] as $key=>$query) {
            $stage='segment_'.$key;
            $row=growthOne($source,$query);
            $matched=growthUInt($row['matched']);
            $local=growthUInt($row['permitted_by_local_flags']??0);
            if ($row['segment']!==$key || $matched>$lifecycle['inventory']['users'] || $local>$matched)
                throw new RuntimeException('segment_inventory_mismatch');
            $counts[$key]=['matched'=>$matched,'permitted_by_local_flags'=>$local];
        }
        $stage='source_reconcile';
        if ($native!==growthNativeIdentity([$life,$segments],$root))
            throw new RuntimeException('native_source_changed_during_refresh');
        if ($schema!==growthSchemaIdentity($source,$queries))
            throw new RuntimeException('source_schema_changed_during_refresh');
        $source->commit();
        return ['format_version'=>GROWTH_FORMAT,'source_cutoff'=>$cutoff,
            'source'=>['native'=>$native,'schema'=>$schema,'server_version'=>$meta['server_version'],
                'session_time_zone'=>$meta['session_time_zone'],
                'query_sha256'=>hash('sha256',growthJson($queries)),
                'compatibility'=>'runtime_contract_validated',
                'native_reference'=>growthNativeReference($native['sha256']),
                'qualification_note'=>'Runtime query and inventory checks are not a new native revision semantic qualification.'],
            'lifecycle'=>$lifecycle,'segments'=>(object)$counts,
            'limitations'=>['local_subscription_not_live_provider','marketing_flags_not_affirmative_consent',
                'retained_positive_sales_not_cash_or_profit','unknown_or_legacy_finance_not_complete',
                'current_snapshot_not_historical_time_travel','segments_overlap_not_send_lists']];
    } catch (Throwable $error) {
        try {$source->rollback();} catch (Throwable) {}
        throw $error;
    } finally {$source->close();}
}
