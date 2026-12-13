<?php
declare(strict_types=1);

require_once __DIR__.'/update_files.php';

/** A private CRM-only logical recovery point before material migration.
 * The installed schema account is used, never an escalated or Native login.
 * No automatic database restoration is authorized by this helper. */
function growthUpdateDumpOption(string $value): string {
    return '"'.strtr($value,["\\"=>"\\\\",'"'=>'\\"',"\n"=>"\\n","\r"=>"\\r","\t"=>"\\t"]).'"';
}
function growthUpdateDatabaseBackup(string $root,array $config,string $dir): array {
    growthUpdateRequireDrain($root);growthUpdatePrivateTree($dir);
    if (!function_exists('proc_open')||!function_exists('proc_close'))
        throw new RuntimeException('update_backup_process_unavailable');
    $db=growthConnect($config['analytics']);
    try {
        growthSchemaBaseline($db);
        $tables=growthRows($db,"SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME");
        foreach ($tables as $table) if (strcasecmp((string)$table['ENGINE'],'InnoDB')!==0)
            throw new RuntimeException('update_backup_nontransactional_schema');
        $hostInfo=$db->host_info;
        $c=$config['analytics'];
        $options=['user'=>$c['user'],'password'=>$c['password']];
        if (str_contains($hostInfo,'UNIX socket')) {
            $options['protocol']='SOCKET';$options['host']='localhost';
            $options['socket']=$c['socket']??(string)ini_get('mysqli.default_socket');
            if ($options['socket']==='') $options['socket']=(string)growthOne($db,'SELECT @@socket AS socket')['socket'];
        } else {
            $options['protocol']='TCP';$options['host']=$c['host'];
            $options['port']=(string)($c['port']??ini_get('mysqli.default_port'));
        }
        $schema=$c['database'];
        if (growthOne($db,'SELECT DATABASE() AS db')['db']!==$schema)
            throw new RuntimeException('update_backup_database_identity_mismatch');
    } finally {$db->close();}
    // Anonymous temporary option-file lifetime is not sufficient for a child
    // on every supported host. Create a mode-0600 file and remove it in finally.
    $opts=$dir.'/dump-client.cnf';$partial=$dir.'/crm.sql.partial';$final=$dir.'/crm.sql';
    foreach ([$opts,$partial,$final] as $path) {
        if (growthUpdateFileAbsent($path)) continue;
        $st=lstat($path);
        if (($st['mode']&0170000)!==0100000||$st['nlink']!==1||!unlink($path))
            throw new RuntimeException('update_backup_storage_unavailable');
    }
    $mask=umask(0077);$out=null;$err=null;$in=null;
    try {
        $content="[client]\n";
        foreach ($options as $name=>$value) $content.=$name.'='.growthUpdateDumpOption((string)$value)."\n";
        $in=fopen($opts,'xb');
        if (!$in||fwrite($in,$content)!==strlen($content)||!fflush($in)||!fsync($in))
            throw new RuntimeException('update_backup_config_write_failed');
        fclose($in);$in=null;
        $out=fopen($partial,'x+b');$err=tmpfile();
        if (!$out||!$err) throw new RuntimeException('update_backup_storage_unavailable');
        $lease=$GLOBALS['growth_runtime_maintenance_lease']??null;
        if (!is_resource($lease)) throw new RuntimeException('update_target_drain_required');
        $proc=@proc_open(['mariadb-dump','--defaults-file='.$opts,'--single-transaction','--skip-lock-tables',
            '--skip-add-locks','--no-create-db','--hex-blob','--quick','--skip-dump-date','--',$schema],
            [0=>['pipe','r'],1=>$out,2=>$err,3=>$lease],$pipes,null,
            ['PATH'=>getenv('PATH')?:'/usr/bin:/bin','LANG'=>'C']);
        if (!is_resource($proc)) throw new RuntimeException('update_backup_process_unavailable');
        fclose($pipes[0]);$exit=proc_close($proc);
        if ($exit!==0) throw new RuntimeException('update_backup_dump_failed');
        if (!fflush($out)||!fsync($out)) throw new RuntimeException('update_backup_write_failed');
        $stat=fstat($out);
        if (!$stat||$stat['size']<=0) throw new RuntimeException('update_backup_empty');
        fclose($out);$out=null;
        $digest=hash_file('sha256',$partial);
        if (!is_string($digest)||!rename($partial,$final))
            throw new RuntimeException('update_backup_write_failed');
        growthGateSyncDirectory($dir);
        return ['sha256'=>$digest,'size'=>$stat['size'],'analytics_target'=>growthUpdateTarget($config),'tables'=>count($tables)];
    } finally {
        umask($mask);
        foreach ([$in,$out,$err] as $stream) if (is_resource($stream)) fclose($stream);
        if (is_file($opts)) unlink($opts);
        if (is_file($partial)) unlink($partial);
    }
}
function growthUpdateVerifyDatabaseBackup(array $config,string $dir,array $record): void {
    if (($record['analytics_target']??null)!==growthUpdateTarget($config)||
        !growthUpdateFileMatches($dir.'/crm.sql',$record))
        throw new RuntimeException('update_backup_verification_failed');
}
