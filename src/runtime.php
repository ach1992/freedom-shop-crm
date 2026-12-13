<?php
declare(strict_types=1);

const GROWTH_FORMAT=1;
final class GrowthGeneratorFailure extends RuntimeException {
    public function __construct(public readonly int $exitStatus,public readonly array $diagnostic=[]) {
        parent::__construct('native_generator_failed');
    }
}

final class GrowthReviewFailure extends RuntimeException {
    public function __construct(public readonly array $diagnostic) {
        parent::__construct('review_source_failed');
    }
}

function growthJson(mixed $value): string {
    return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
}

function growthConfig(string $path): array {
    $raw=file_get_contents($path);
    if ($raw===false) throw new RuntimeException('config_unreadable');
    $config=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($config) || !is_array($config['instances']??null) || !$config['instances'])
        throw new RuntimeException('config_instances_missing');
    growthValidateConnection($config['analytics']??[]);
    // Fresh install uses the CRM store only; reject obsolete inline data
    // rather than silently treating it as verified database policy.
    if (array_key_exists('planning',$config))
        throw new RuntimeException('config_contains_planning_data');
    // Request scope exists only in trusted, in-memory application context.
    unset($config['_authorized_instances'],$config['_principal_capabilities'],$config['_coordinate_instances'],$config['_principal_name'],$config['_principal_transport']);
    return $config;
}

function growthVisibleInstances(array $config): array {
    return isset($config['_authorized_instances'])?
        array_intersect_key($config['instances'],array_fill_keys($config['_authorized_instances'],true)):
        $config['instances'];
}

function growthScopeRestricted(array $config): bool {
    return count(growthVisibleInstances($config))!==count($config['instances']);
}

// Cross-instance protective policy still runs against all configured peers.
// Only installation-wide counts and identity hashes are hidden from a narrow
// principal; protection/coverage facts remain applicable to its own instance.
function growthPublicPolicySummary(array $config,?array $summary): ?array {
    if ($summary===null||!growthScopeRestricted($config)) return $summary;
    return array_intersect_key($summary,array_flip(['format_version','reservations_provided','test_accounts_provided']))
        +['scope'=>'shared_protection','global_counts_visible'=>false];
}

function growthValidateInstance(string $key,mixed $instance,array $analytics): void {
    if ($key==='' || strlen($key)>255 || !is_array($instance)
        || !is_string($instance['name']??null) || trim($instance['name'])===''
        || !is_string($instance['native_root']??null) || $instance['native_root']==='')
        throw new RuntimeException('config_invalid_instance');
    growthValidateConnection($instance['source']??[]);
    // Schemas remain independent even when the operator uses a shared
    // login. The source transaction is read-only regardless of grants.
    if (strcasecmp($instance['source']['database'],$analytics['database'])===0)
        throw new RuntimeException('analytics_source_schema_not_distinct');
    if (array_key_exists('fresh_for_seconds',$instance) &&
        (!is_int($instance['fresh_for_seconds']) || $instance['fresh_for_seconds']<=0))
        throw new RuntimeException('config_invalid_fresh_for_seconds');
    foreach (['lifecycle_timeout_seconds','segment_timeout_seconds'] as $field)
        if (array_key_exists($field,$instance) && (!is_int($instance[$field]) || $instance[$field]<0))
            throw new RuntimeException('config_invalid_statement_timeout');
    if (isset($instance['qualified_native_sha256']) &&
        (!is_string($instance['qualified_native_sha256']) ||
            !preg_match('/^[a-f0-9]{64}$/D',$instance['qualified_native_sha256'])))
        throw new RuntimeException('config_invalid_native_fingerprint');
}

function growthValidateConnection(array $c): void {
    foreach (['host','database','user','password'] as $field)
        if (!is_string($c[$field]??null) || ($field!=='password' && $c[$field]===''))
            throw new RuntimeException('config_invalid_connection');
    if (strcasecmp($c['user'],'root')===0) throw new RuntimeException('config_requires_non_root_account');
    if (isset($c['port']) && (!is_int($c['port']) || $c['port']<1 || $c['port']>65535))
        throw new RuntimeException('config_invalid_port');
    if (isset($c['socket']) && !is_string($c['socket']))
        throw new RuntimeException('config_invalid_socket');
}

function growthConnect(array $c): mysqli {
    $db=new mysqli($c['host'],$c['user'],$c['password'],$c['database'],$c['port']??null,$c['socket']??null);
    $db->set_charset('utf8mb4');
    // The native queries use epoch cutoffs and UNIX_TIMESTAMP of stored
    // database values; do not override the installation's session time zone.
    return $db;
}

function growthSourceId(array $instance): string {
    $c=$instance['source'];
    return hash('sha256',growthJson([$c['host'],$c['port']??null,$c['socket']??null,$c['database']]));
}

function growthError(Throwable $error,string $stage): array {
    // Native SQL errors may include rows, query text or connection details.
    // Keep error identity/phase without publishing arbitrary exception text.
    if ($error instanceof mysqli_sql_exception)
        return ['stage'=>$stage,'code'=>'database_error','errno'=>$error->getCode(),'sqlstate'=>$error->getSqlState()];
    if ($error instanceof GrowthGeneratorFailure)
        return ['stage'=>$stage,'code'=>'native_generator_failed','exit_status'=>$error->exitStatus,'native'=>$error->diagnostic];
    if ($error instanceof GrowthReviewFailure)
        return ['stage'=>$stage,'code'=>'review_source_failed','source_error'=>$error->diagnostic];
    $msg=$error->getMessage();
    $safe=$error instanceof RuntimeException && preg_match('/^[a-z][a-z0-9_]*$/D',$msg);
    return ['stage'=>$stage,'code'=>$safe?$msg:($error instanceof JsonException?'invalid_json':'unexpected_error'),'type'=>get_class($error)];
}

function growthRows(mysqli $db,string $query): array {
    $result=$db->query($query);
    if (!$result instanceof mysqli_result) throw new RuntimeException('expected_read_result');
    try {return $result->fetch_all(MYSQLI_ASSOC);}
    finally {$result->free();}
}

function growthOne(mysqli $db,string $query): array {
    $rows=growthRows($db,$query);
    if (count($rows)!==1) throw new RuntimeException('expected_single_row');
    return $rows[0];
}

function growthStatement(mysqli $db,string $sql,string $types,array $params): mysqli_stmt {
    $stmt=$db->prepare($sql);
    if ($types!=='') $stmt->bind_param($types,...$params);
    $stmt->execute();
    return $stmt;
}

function growthWritePrivateJson(string $path,mixed $manifest,string $errorPrefix): void {
    // Exclusive create prevents replacing an approved or previously saved
    // draft. Operators choose a private directory outside public web paths.
    $data=growthJson($manifest)."\n";
    $old=umask(0077);
    try {$file=@fopen($path,'xb');}
    finally {umask($old);}
    if ($file===false) throw new RuntimeException($errorPrefix.'_output_not_created');
    $complete=false;
    try {
        $n=fwrite($file,$data);
        if ($n!==strlen($data)||!fflush($file)||!fsync($file))
            throw new RuntimeException($errorPrefix.'_output_write_failed');
        $complete=true;
    } finally {
        fclose($file);
        if (!$complete) @unlink($path);
    }
}

// Shared exact quota arithmetic for draft allocation and economic sizing.
// The ratio is a basis-point fraction, not an audience-size limit.
function growthTreatmentQuota(int $n,int $bps): array {
    $rem=($n%10000)*$bps;
    return [intdiv($n,10000)*$bps+intdiv($rem,10000),$rem%10000];
}
function growthTreatmentCount(int $n,int $bps): int {
    [$target,$remainder]=growthTreatmentQuota($n,$bps);
    return $target+(int)($remainder>=5000);
}

// The result hash always sees every matching row. The page is only a
// contiguous prefix from offset, bounded by caller-selected rows/bytes.
// Once the next row cannot fit, never skip it in favor of a smaller row.
function growthResultPageAppend(array &$s,array $row,string $json): void {
    $q=$s['query'];
    if ($s['page_stopped']||count($s['rows'])>=$q['limit']) return;
    $added=strlen($json)+($s['rows']?1:0);
    $budget=$q['page_bytes']??null;
    if ($budget!==null&&$added>$budget-$s['rows_json_bytes']) {
        $s['page_stopped']=true;
        if ($s['rows']) return;
        // A single row may exceed the requested budget. Preserve forward
        // progress and report it explicitly; callers may narrow projection.
        $s['row_exceeds_byte_budget']=true;
    }
    $s['rows'][]=$row;$s['rows_json_bytes']+=$added;
}
