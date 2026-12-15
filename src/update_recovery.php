<?php
declare(strict_types=1);

require_once __DIR__.'/update_files.php';

/** FPM can omit PATH and PHP's open_basedir can prevent inspecting
 * executables outside the web root. Resolve using an actual shell-free
 * version probe with the application's own authority. Only private
 * installation configuration can select an explicit executable. */
function growthUpdateProcessEnvironment(): array {
    $dirs=explode(':',getenv('PATH')?:'');
    $dirs=array_filter($dirs,static fn($dir)=>str_starts_with($dir,'/'));
    return ['PATH'=>implode(':',array_unique([...$dirs,'/usr/local/sbin','/usr/local/bin','/usr/sbin','/usr/bin','/sbin','/bin']))];
}
function growthUpdateExecutable(array $config,string $tool): string {
    $names=['detach'=>'setsid','backup'=>'mariadb-dump'];
    $name=$names[$tool];
    if (!function_exists('proc_open')||!function_exists('proc_close'))
        throw new RuntimeException($tool==='backup'?'update_backup_process_unavailable':'update_worker_process_unavailable');
    $tools=$config['update_executables']??[];
    if (!is_array($tools)) throw new RuntimeException('update_executables_invalid');
    $env=growthUpdateProcessEnvironment()+['LANG'=>'C'];
    if (array_key_exists($name,$tools)) {
        $path=$tools[$name];
        if (!is_string($path)||!str_starts_with($path,'/')||str_contains($path,"\0"))
            throw new RuntimeException('update_executables_invalid');
        $candidates=[$path];
    } else $candidates=array_map(static fn($dir)=>rtrim($dir,'/').'/'.$name,explode(':',$env['PATH']));
    $diagnostic=tmpfile();
    if (!$diagnostic) throw new RuntimeException('update_tool_diagnostics_unavailable');
    try {
        foreach ($candidates as $path) {
            $proc=@proc_open([$path,'--version'],[0=>['pipe','r'],1=>$diagnostic,2=>$diagnostic],$pipes,null,$env);
            if (!is_resource($proc)) continue;
            fclose($pipes[0]);
            if (proc_close($proc)===0) return $path;
        }
    } finally {fclose($diagnostic);}
    throw new RuntimeException($tool==='backup'?'update_backup_tool_unavailable':'update_detach_tool_unavailable');
}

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
    $dump=growthUpdateExecutable($config,'backup');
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
        $proc=@proc_open([$dump,'--defaults-file='.$opts,'--single-transaction','--skip-lock-tables',
            '--skip-add-locks','--no-create-db','--hex-blob','--quick','--skip-dump-date','--',$schema],
            [0=>['pipe','r'],1=>$out,2=>$err,3=>$lease],$pipes,null,
            growthUpdateProcessEnvironment()+['LANG'=>'C']);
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
