<?php
declare(strict_types=1);

/** Versioned CRM-only DDL. Each additive step is observed before and after
 * execution because MariaDB DDL commits implicitly. No Native connection,
 * arbitrary SQL input, credentials, or automatic startup migration. */
function growthSchemaMigrations(): array {
    return ['0001_durable_intent'=>['columns'=>[
        'approval_sha256'=>['CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL','char(64)','YES','ascii_bin'],
        'intent_state'=>["ENUM('prepared','ready','admitted','review_required','failed','cancelled') NULL","enum('prepared','ready','admitted','review_required','failed','cancelled')",'YES',null],
        'intent_revision'=>['CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL','char(64)','YES','ascii_bin'],
        'intent_payload'=>['JSON NULL','longtext','YES','utf8mb4_bin'],
        'intent_preview'=>['JSON NULL','longtext','YES','utf8mb4_bin'],
        'intent_error'=>['JSON NULL','longtext','YES','utf8mb4_bin'],
        'prepared_by'=>['JSON NULL','longtext','YES','utf8mb4_bin'],
        'executed_by'=>['JSON NULL','longtext','YES','utf8mb4_bin'],
        'intent_updated_at'=>['DATETIME(6) NULL','datetime(6)','YES',null]
    ],'attempt_table'=>growthSchemaAttemptDdl()],
        '0002_durable_plan'=>['tables'=>growthSchemaPlanDdl()],
        '0003_local_intent'=>['columns'=>[
            'actor_id'=>['BIGINT NULL','bigint','YES',null],
            'actor_row_id'=>['BIGINT NULL','bigint','YES',null]
        ],'nullable_existing'=>['actor_id','actor_row_id']],
        '0004_reward_cost'=>['table'=>'growth_economic_arm','columns'=>[
            'service_reward_toman'=>['BIGINT UNSIGNED NULL','bigint unsigned','YES',null]
        ]]];
}
function growthSchemaAttemptDdl(): string {
    return <<<'SQL'
CREATE TABLE IF NOT EXISTS growth_operation_attempt (
    attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    action ENUM('execute','retry','reconcile') NOT NULL,
    intent_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    approval_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    actor JSON NOT NULL,
    started_at DATETIME(6) NOT NULL DEFAULT UTC_TIMESTAMP(6),
    finished_at DATETIME(6) NULL,
    outcome JSON NULL,
    KEY growth_operation_attempt_history(operation_id,attempt_id),
    FOREIGN KEY (operation_id) REFERENCES growth_operation(operation_id)
) ENGINE=InnoDB;
SQL;
}
function growthSchemaPlanDdl(): array {
    return [
        'growth_operation_plan'=><<<'SQL'
CREATE TABLE IF NOT EXISTS growth_operation_plan (
    plan_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    instance_key VARBINARY(255) NOT NULL,
    source_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id BIGINT NOT NULL,
    actor_row_id BIGINT NOT NULL,
    initial_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    definition JSON NOT NULL,
    prepared_by JSON NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT UTC_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT UTC_TIMESTAMP(6),
    KEY growth_plan_history(instance_key,source_id,actor_id,actor_row_id,created_at,plan_id)
) ENGINE=InnoDB;
SQL,
        'growth_operation_plan_step'=><<<'SQL'
CREATE TABLE IF NOT EXISTS growth_operation_plan_step (
    operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    plan_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    KEY growth_plan_step_plan(plan_id,operation_id),
    FOREIGN KEY (plan_id) REFERENCES growth_operation_plan(plan_id)
) ENGINE=InnoDB;
SQL
    ];
}
function growthSchemaPlanTableValid(mysqli $db,string $table): bool {
    $cols=growthSchemaColumns($db,$table);
    if (!$cols) return false;
    $id=['','char(32)','NO','ascii_bin'];$hash=['','char(64)','NO','ascii_bin'];
    $expected=$table==='growth_operation_plan'?[
        'plan_id'=>$id,'instance_key'=>['','varbinary(255)','NO',null],'source_id'=>$hash,
        'actor_id'=>['','bigint','NO',null],'actor_row_id'=>['','bigint','NO',null],
        'initial_sha256'=>$hash,'revision'=>$hash,'definition'=>['','longtext','NO','utf8mb4_bin'],
        'prepared_by'=>['','longtext','NO','utf8mb4_bin'],'created_at'=>['','datetime(6)','NO',null],
        'updated_at'=>['','datetime(6)','NO',null]
    ]:['operation_id'=>$id,'plan_id'=>$id];
    foreach ($expected as $name=>$spec)
        if (!isset($cols[$name])||!growthSchemaColumnMatches($cols[$name],$spec))
            throw new RuntimeException('migration_plan_table_incompatible');
    growthSchemaRequireEngine($db,$table);
    if ($table==='growth_operation_plan') {
        growthSchemaRequireKey($db,$table,'PRIMARY',['plan_id'],true);
        growthSchemaRequireKey($db,$table,'growth_plan_history',['instance_key','source_id','actor_id','actor_row_id','created_at','plan_id'],false);
        foreach (['definition','prepared_by'] as $json) growthSchemaRequireJson($db,$table,$json);
    } else {
        growthSchemaRequireKey($db,$table,'PRIMARY',['operation_id'],true);
        growthSchemaRequireKey($db,$table,'growth_plan_step_plan',['plan_id','operation_id'],false);
        $fk=growthRows($db,"SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='growth_operation_plan_step' AND REFERENCED_TABLE_SCHEMA=DATABASE()");
        if (!in_array(['COLUMN_NAME'=>'plan_id','REFERENCED_TABLE_NAME'=>'growth_operation_plan','REFERENCED_COLUMN_NAME'=>'plan_id'],$fk,true))
            throw new RuntimeException('migration_plan_foreign_key_missing');
    }
    return true;
}
function growthSchemaKeys(mysqli $db,string $table): array {
    $s=growthStatement($db,'SELECT INDEX_NAME,NON_UNIQUE,COLUMN_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX','s',[$table]);
    try {$rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$s->close();}
    $keys=[];
    foreach ($rows as $row) {
        $name=$row['INDEX_NAME'];$keys[$name]['unique']=(int)$row['NON_UNIQUE']===0;
        $keys[$name]['columns'][]=$row['COLUMN_NAME'];
    }
    return $keys;
}
function growthSchemaRequireKey(mysqli $db,string $table,string $name,array $columns,bool $unique): void {
    $keys=growthSchemaKeys($db,$table);
    if (($keys[$name]??null)!==['unique'=>$unique,'columns'=>$columns])
        throw new RuntimeException('migration_key_incompatible');
}
function growthSchemaRequireEngine(mysqli $db,string $table): void {
    $s=growthStatement($db,'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?','s',[$table]);
    try {$row=$s->get_result()->fetch_assoc();} finally {$s->close();}
    if (strcasecmp((string)($row['ENGINE']??''),'InnoDB')!==0) throw new RuntimeException('migration_engine_incompatible');
}
function growthSchemaRequireJson(mysqli $db,string $table,string $column): void {
    $s=growthStatement($db,'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=?','s',[$table]);
    try {$checks=array_column($s->get_result()->fetch_all(MYSQLI_ASSOC),'CHECK_CLAUSE');} finally {$s->close();}
    $checks=array_map(static fn($c)=>strtolower(str_replace([chr(96),' '],'',$c)),$checks);
    if (!in_array('json_valid('.strtolower($column).')',$checks,true))
        throw new RuntimeException('migration_json_constraint_missing');
}
function growthSchemaAttemptTableValid(mysqli $db): bool {
    $cols=growthSchemaColumns($db,'growth_operation_attempt');
    if (!$cols) return false;
    $expected=[
        'attempt_id'=>['','bigint(20) unsigned','NO',null],
        'operation_id'=>['','char(32)','NO','ascii_bin'],
        'action'=>['',"enum('execute','retry','reconcile')",'NO',null],
        'intent_revision'=>['','char(64)','YES','ascii_bin'],
        'approval_sha256'=>['','char(64)','YES','ascii_bin'],
        'actor'=>['','longtext','NO','utf8mb4_bin'],
        'started_at'=>['','datetime(6)','NO',null],
        'finished_at'=>['','datetime(6)','YES',null],
        'outcome'=>['','longtext','YES','utf8mb4_bin']
    ];
    foreach ($expected as $name=>$spec)
        if (!isset($cols[$name])||!growthSchemaColumnMatches($cols[$name],$spec))
            throw new RuntimeException('migration_attempt_table_incompatible');
    growthSchemaRequireEngine($db,'growth_operation_attempt');
    growthSchemaRequireKey($db,'growth_operation_attempt','PRIMARY',['attempt_id'],true);
    growthSchemaRequireKey($db,'growth_operation_attempt','growth_operation_attempt_history',['operation_id','attempt_id'],false);
    if (!str_contains($cols['attempt_id']['EXTRA'],'auto_increment'))
        throw new RuntimeException('migration_attempt_identity_incompatible');
    foreach (['actor','outcome'] as $json) growthSchemaRequireJson($db,'growth_operation_attempt',$json);
    $fk=growthRows($db,"SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='growth_operation_attempt' AND REFERENCED_TABLE_SCHEMA=DATABASE()");
    if (!in_array(['COLUMN_NAME'=>'operation_id','REFERENCED_TABLE_NAME'=>'growth_operation','REFERENCED_COLUMN_NAME'=>'operation_id'],$fk,true))
        throw new RuntimeException('migration_attempt_foreign_key_missing');
    return true;
}
function growthSchemaColumns(mysqli $db,string $table): array {
    $s=growthStatement($db,'SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLLATION_NAME,ORDINAL_POSITION,EXTRA
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION','s',[$table]);
    try {return array_column($s->get_result()->fetch_all(MYSQLI_ASSOC),null,'COLUMN_NAME');}
    finally {$s->close();}
}
function growthSchemaColumnMatches(array $column,array $definition): bool {
    $normalize=static fn($v)=>preg_replace('/^(bigint|int)\([0-9]+\)/','$1',$v);
    return $normalize($column['COLUMN_TYPE'])===$normalize($definition[1]) && $column['IS_NULLABLE']===$definition[2] &&
        ($definition[3]===null || $column['COLLATION_NAME']===$definition[3]);
}
function growthSchemaBaseline(mysqli $db): void {
    // Require the actual independent CRM store and its journal, not merely
    // a database name or a user-supplied claimed version.
    foreach ([
        'growth_instance_state'=>['instance_key','good_result'],
        'growth_review_state'=>['instance_key','good_result'],
        'growth_planning_state'=>['id','reservations_known'],
        'growth_campaign_reservation'=>['campaign_key','campaign_id'],
        'growth_campaign_arm'=>['campaign_key','user_id','arm'],
        'growth_planning_test_account'=>['user_id'],
        'growth_planning_proposal'=>['proposal_key','instance_key'],
        'growth_economic_scenario'=>['scenario_key','instance_key'],
        'growth_economic_arm'=>['scenario_key','arm'],
        'growth_campaign_measurement'=>['campaign_key','source_id'],
        'growth_campaign_journey'=>['campaign_key','source_id'],
        'growth_operation'=>['operation_id','instance_key','source_id','actor_id','actor_row_id','domain',
            'request_sha256','approval_sha256','preview_evidence','request_payload','result','completed_at']
    ] as $table=>$required) {
        $cols=growthSchemaColumns($db,$table);
        if (array_diff($required,array_keys($cols))) throw new RuntimeException('migration_crm_baseline_incompatible');
    }
    growthSchemaRequireEngine($db,'growth_operation');
    growthSchemaRequireKey($db,'growth_operation','PRIMARY',['operation_id'],true);
    // Reject a schema containing the Native ownership tables even if
    // unrelated CRM-like tables were accidentally installed there.
    if (growthSchemaColumns($db,'users') || growthSchemaColumns($db,'service_operations'))
        throw new RuntimeException('migration_native_schema_not_allowed');
}
function growthSchemaMigrationStatus(mysqli $db): array {
    growthSchemaBaseline($db);
    $ledger=growthSchemaColumns($db,'growth_schema_migration');
    $stored=[];
    if ($ledger) {
        if (array_diff(['migration_id','migration_sha256','started_at','completed_at'],array_keys($ledger)))
            throw new RuntimeException('migration_ledger_incompatible');
        growthSchemaRequireEngine($db,'growth_schema_migration');
        growthSchemaRequireKey($db,'growth_schema_migration','PRIMARY',['migration_id'],true);
        foreach ([
            'migration_id'=>['','varchar(128)','NO','ascii_bin'],
            'migration_sha256'=>['','char(64)','NO','ascii_bin'],
            'started_at'=>['','datetime(6)','NO',null],
            'completed_at'=>['','datetime(6)','YES',null]
        ] as $field=>$spec) if (!growthSchemaColumnMatches($ledger[$field],$spec))
            throw new RuntimeException('migration_ledger_incompatible');
        $stored=array_column(growthRows($db,'SELECT * FROM growth_schema_migration ORDER BY migration_id'),null,'migration_id');
    }
    $definitions=growthSchemaMigrations();
    if (array_diff(array_keys($stored),array_keys($definitions)))
        throw new RuntimeException('migration_unknown_applied_step');
    $items=[];
    foreach ($definitions as $id=>$migration) {
        $fields=$migration['columns']??[];
        $table=$migration['table']??'growth_operation';$cols=growthSchemaColumns($db,$table);
        $digest=hash('sha256',growthJson($migration));
        $row=$stored[$id]??null;
        if ($row!==null&&!hash_equals($row['migration_sha256'],$digest))
            throw new RuntimeException('migration_identity_conflict');
        $pending=[];
        foreach ($fields as $name=>$definition) {
            if (isset($cols[$name]) && growthSchemaColumnMatches($cols[$name],$definition)) {
                if (str_starts_with($definition[0],'JSON ')) growthSchemaRequireJson($db,$table,$name);
                continue;
            }
            if ($name==='approval_sha256' && isset($cols[$name]) &&
                $cols[$name]['COLUMN_TYPE']==='char(64)' && $cols[$name]['COLLATION_NAME']==='ascii_bin' &&
                $cols[$name]['IS_NULLABLE']==='NO') {$pending[]=$name;continue;}
            if (in_array($name,$migration['nullable_existing']??[],true)) {
                $prior=$definition;$prior[2]='NO';
                if (isset($cols[$name])&&growthSchemaColumnMatches($cols[$name],$prior)) {$pending[]=$name;continue;}
                throw new RuntimeException('migration_column_incompatible');
            }
            if (!isset($cols[$name])&&$name!=='approval_sha256') {$pending[]=$name;continue;}
            throw new RuntimeException('migration_column_incompatible');
        }
        $tablePending=isset($migration['attempt_table'])&&!growthSchemaAttemptTableValid($db);
        $pendingTables=[];
        foreach ($migration['tables']??[] as $table=>$ddl)
            if (!growthSchemaPlanTableValid($db,$table)) $pendingTables[]=$table;
        if ($row!==null&&$row['completed_at']!==null&&($pending||$tablePending||$pendingTables))
            throw new RuntimeException('migration_completed_postcondition_failed');
        $items[$id]=['sha256'=>$digest,'pending_columns'=>$pending,'pending_attempt_table'=>$tablePending,'pending_tables'=>$pendingTables,'started_at'=>$row['started_at']??null,
            'completed_at'=>$row['completed_at']??null,'state'=>$pending||$tablePending||$pendingTables?'pending':($row!==null&&$row['completed_at']!==null?'applied':'verified_unrecorded')];
    }
    return $items;
}
function growthSchemaMigrate(mysqli $db): array {
    // Only called by trusted maintenance under the actual CRM writer drain.
    // Serialize migration commands without taking ownership of Native locks.
    $lock='crm_schema_migration:'.substr(hash('sha256',(string)growthOne($db,'SELECT DATABASE() AS db')['db']),0,40);
    $s=growthStatement($db,'SELECT GET_LOCK(?,0) AS acquired','s',[$lock]);
    try {$acquired=(int)$s->get_result()->fetch_assoc()['acquired'];} finally {$s->close();}
    if ($acquired!==1) throw new RuntimeException('migration_in_progress');
    try {
        $status=growthSchemaMigrationStatus($db);
        if (!growthSchemaColumns($db,'growth_schema_migration')) $db->query("CREATE TABLE IF NOT EXISTS growth_schema_migration (
            migration_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            migration_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            started_at DATETIME(6) NOT NULL DEFAULT UTC_TIMESTAMP(6),completed_at DATETIME(6) NULL
        ) ENGINE=InnoDB");
        foreach (growthSchemaMigrations() as $id=>$migration) {
            $fields=$migration['columns']??[];$columnTable=$migration['table']??'growth_operation';
            if ($status[$id]['state']==='applied') continue;
            growthStatement($db,'INSERT INTO growth_schema_migration(migration_id,migration_sha256) VALUES(?,?)
                ON DUPLICATE KEY UPDATE migration_id=migration_id','ss',[$id,$status[$id]['sha256']])->close();
            foreach ($status[$id]['pending_columns'] as $name) {
                $definition=$fields[$name];
                // All identifiers and definitions are committed code constants.
                $alter=$name==='approval_sha256'||in_array($name,$migration['nullable_existing']??[],true)?'MODIFY COLUMN':'ADD COLUMN';
                $db->query('ALTER TABLE '.$columnTable.' '.$alter.' `'.$name.'` '.$definition[0]);
                $cols=growthSchemaColumns($db,$columnTable);
                if (!isset($cols[$name])||!growthSchemaColumnMatches($cols[$name],$definition))
                    throw new RuntimeException('migration_step_postcondition_failed');
            }
            if ($status[$id]['pending_attempt_table']) $db->query($migration['attempt_table']);
            foreach ($status[$id]['pending_tables'] as $table) $db->query($migration['tables'][$table]);
            $post=growthSchemaMigrationStatus($db)[$id];
            if ($post['pending_columns']||$post['pending_attempt_table']||$post['pending_tables'])
                throw new RuntimeException('migration_postcondition_failed');
            growthStatement($db,'UPDATE growth_schema_migration SET completed_at=UTC_TIMESTAMP(6) WHERE migration_id=? AND completed_at IS NULL','s',[$id])->close();
        }
        return growthSchemaMigrationStatus($db);
    } finally {try {growthStatement($db,'SELECT RELEASE_LOCK(?)','s',[$lock])->close();} catch (Throwable) {}}
}
