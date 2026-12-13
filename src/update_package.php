<?php
declare(strict_types=1);

/** Official package format and exact managed-member verification.
 * No activation, SQL, or remote execution occurs in this module. */
require_once __DIR__.'/runtime.php';
if (!function_exists('growthGateDirectory')) require_once __DIR__.'/runtime_gate.php';

function growthUpdateVersion(mixed $v): bool {
    return is_string($v)&&preg_match('/^v(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)$/D',$v)===1;
}
function growthUpdateDigest(mixed $v,int $length=64): bool {
    return is_string($v)&&strlen($v)===$length&&preg_match('/^[a-f0-9]+$/D',$v)===1;
}
function growthUpdateAssetNames(string $version): array {
    if (!growthUpdateVersion($version)) throw new RuntimeException('release_version_invalid');
    $base='freedom-shop-crm-'.$version;
    return ['archive'=>$base.'.zip','manifest'=>$base.'.manifest.json','sums'=>'SHA256SUMS'];
}
/** Mirrors the existing runtime_package.py membership boundary. The
 * manifest enumerates the exact version-specific files within it. */
function growthUpdateMember(string $name): bool {
    if (!preg_match('~^(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*$~D',$name)) return false;
    if (str_ends_with($name,'.py')) return false;
    return in_array($name,['api.php','openapi.php','owner.php','database/schema.sql','LICENSE'],true)||
        str_starts_with($name,'src/')||
        (str_starts_with($name,'scripts/')&&str_ends_with($name,'.php'))||
        (str_starts_with($name,'config/')&&str_ends_with($name,'.example.json'));
}
function growthUpdateMemberDigest(array $members): string {
    ksort($members,SORT_STRING);$hash=hash_init('sha256');
    foreach ($members as $name=>$record) hash_update($hash,$record['sha256'].'  '.$name."\n");
    return hash_final($hash);
}
function growthUpdateManifest(string $raw,string $trustedDigest,?string $version=null,?string $commit=null): array {
    if (!growthUpdateDigest($trustedDigest)||!hash_equals($trustedDigest,hash('sha256',$raw)))
        throw new RuntimeException('release_manifest_digest_mismatch');
    $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($m)||($m['format_version']??null)!==1||($m['product']??null)!=='freedom-shop-crm'||
        !growthUpdateVersion($m['version']??null)||!growthUpdateDigest($m['commit']??null,40)||
        !growthUpdateDigest($m['tree']??null,40)||!growthUpdateDigest($m['runtime_sha256']??null)||
        !is_array($m['archive']??null)||!is_array($m['members']??null)||!is_array($m['migrations']??null)||
        !is_array($m['qualified_native_commits']??null)||!array_is_list($m['qualified_native_commits']))
        throw new RuntimeException('release_manifest_invalid');
    if (($version!==null&&$version!==$m['version'])||($commit!==null&&$commit!==$m['commit']))
        throw new RuntimeException('release_manifest_identity_mismatch');
    if (($m['archive']['name']??null)!==growthUpdateAssetNames($m['version'])['archive']||
        !is_int($m['archive']['size']??null)||$m['archive']['size']<=0||!growthUpdateDigest($m['archive']['sha256']??null))
        throw new RuntimeException('release_archive_identity_invalid');
    foreach (['api.php','openapi.php','database/schema.sql','LICENSE','src/runtime.php','src/schema_migrations.php','scripts/growth.php'] as $name)
        if (!isset($m['members'][$name])) throw new RuntimeException('release_required_member_missing');
    growthUpdateManifestMembers($m);
    foreach ($m['qualified_native_commits'] as $ref)
        if (!growthUpdateDigest($ref,40)) throw new RuntimeException('release_native_evidence_invalid');
    return $m;
}
/** Shared byte/lineage rules for both release manifests and explicit
 * unreleased predecessor evidence. A predecessor has no release version. */
function growthUpdateManifestMembers(array $m): void {
    foreach ($m['members'] as $name=>$record) {
        if (!is_string($name)||!growthUpdateMember($name)||!is_array($record)||!is_int($record['size']??null)||
            $record['size']<0||!growthUpdateDigest($record['sha256']??null))
            throw new RuntimeException('release_manifest_member_invalid');
        for ($parent=dirname($name);$parent!=='.';$parent=dirname($parent))
            if (isset($m['members'][$parent])) throw new RuntimeException('release_manifest_member_collision');
    }
    foreach ($m['migrations'] as $id=>$digest)
        if (!is_string($id)||$id===''||!growthUpdateDigest($digest)) throw new RuntimeException('release_migration_identity_invalid');
    if (!hash_equals($m['runtime_sha256'],growthUpdateMemberDigest($m['members'])))
        throw new RuntimeException('release_runtime_digest_mismatch');
}
function growthUpdatePredecessorManifest(string $raw,string $trustedDigest): array {
    if (!growthUpdateDigest($trustedDigest)||!hash_equals($trustedDigest,hash('sha256',$raw)))
        throw new RuntimeException('release_manifest_digest_mismatch');
    $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($m)||($m['format_version']??null)!==1||($m['product']??null)!=='freedom-shop-crm'||
        ($m['kind']??null)!=='manual_predecessor'||!growthUpdateDigest($m['commit']??null,40)||
        !growthUpdateDigest($m['tree']??null,40)||!growthUpdateDigest($m['runtime_sha256']??null)||
        !is_array($m['members']??null)||!is_array($m['migrations']??null))
        throw new RuntimeException('update_predecessor_manifest_invalid');
    foreach (['api.php','openapi.php','database/schema.sql','LICENSE','src/runtime.php','scripts/growth.php'] as $name)
        if (!isset($m['members'][$name])) throw new RuntimeException('release_required_member_missing');
    growthUpdateManifestMembers($m);
    return $m;
}
function growthUpdatePath(string $root,string $name,bool $create=false): string {
    if (!growthUpdateMember($name)||realpath($root)!==$root||!is_dir($root))
        throw new RuntimeException('release_runtime_path_invalid');
    $parts=explode('/',$name);$path=$root;
    foreach (array_slice($parts,0,-1) as $part) {
        $path.='/'.$part;clearstatcache(true,$path);$st=@lstat($path);
        if ($st===false) {
            if (!$create) {
                $entries=@scandir(dirname($path));
                if ($entries===false||in_array($part,$entries,true))
                    throw new RuntimeException('release_runtime_parent_invalid');
                return $root.'/'.$name;
            }
            if (@mkdir($path,0700)) growthGateSyncDirectory(dirname($path));
            clearstatcache(true,$path);$st=@lstat($path);
        }
        if ($st===false||($st['mode']&0170000)!==0040000) throw new RuntimeException('release_runtime_parent_invalid');
    }
    $path.='/'.end($parts);clearstatcache(true,$path);$st=@lstat($path);
    if ($st!==false&&(($st['mode']&0170000)!==0100000||$st['nlink']!==1))
        throw new RuntimeException('release_runtime_member_path_invalid');
    return $path;
}
function growthUpdateVerifyTree(string $root,array $manifest): array {
    $mismatch=[];
    foreach ($manifest['members'] as $name=>$record) {
        try {
            $path=growthUpdatePath($root,$name);
            if (!is_file($path)||filesize($path)!==$record['size']||
                !hash_equals($record['sha256'],(string)hash_file('sha256',$path))) $mismatch[]=$name;
        } catch (RuntimeException $e) {$mismatch[]=$name;}
    }
    return ['verified'=>!$mismatch,'runtime_sha256'=>$manifest['runtime_sha256'],'members'=>count($manifest['members']),'mismatched'=>$mismatch];
}
function growthUpdateOpenArchive(string $path,array $manifest): ZipArchive {
    clearstatcache(true,$path);
    if (!is_file($path)||filesize($path)!==$manifest['archive']['size']||
        !hash_equals($manifest['archive']['sha256'],(string)hash_file('sha256',$path)))
        throw new RuntimeException('release_archive_digest_mismatch');
    if (!class_exists('ZipArchive')) throw new RuntimeException('release_zip_unavailable');
    $zip=new ZipArchive;
    if ($zip->open($path,ZipArchive::RDONLY)!==true) throw new RuntimeException('release_archive_invalid');
    return $zip;
}
/** Inspect every member before copying any bytes to an empty private
 * staging directory. Stream individual regular files, never extractAll. */
function growthUpdateStage(string $archive,array $manifest,string $stage): array {
    if (realpath($stage)!==$stage||!is_dir($stage)||is_link($stage)||((fileperms($stage)&077)!==0)||
        scandir($stage)!==['.','..']) throw new RuntimeException('release_stage_not_empty_private');
    $zip=growthUpdateOpenArchive($archive,$manifest);
    try {
        $found=[];$dirs=[];$total=0;
        foreach ($manifest['members'] as $name=>$record) {
            if ($record['size']>PHP_INT_MAX-$total) throw new RuntimeException('release_stage_size_unavailable');
            $total+=$record['size'];
            for ($p=dirname($name);$p!=='.';$p=dirname($p)) $dirs[$p.'/']=true;
        }
        $entries=[];
        for ($i=0;$i<$zip->numFiles;$i++) {
            $stat=$zip->statIndex($i,ZipArchive::FL_UNCHANGED);
            if (!$stat||!is_string($name=$stat['name']??null)||isset($entries[$name]))
                throw new RuntimeException('release_archive_member_duplicate');
            $entries[$name]=true;
            $opsys=0;$attributes=0;
            if (!$zip->getExternalAttributesIndex($i,$opsys,$attributes))
                throw new RuntimeException('release_archive_member_invalid');
            $type=$opsys===ZipArchive::OPSYS_UNIX?(($attributes>>16)&0170000):0;
            if (str_ends_with($name,'/')) {
                if (!isset($dirs[$name])||($type!==0&&$type!==0040000)||$stat['size']!==0)
                    throw new RuntimeException('release_archive_directory_invalid');
                continue;
            }
            $expected=$manifest['members'][$name]??null;
            if ($expected===null||($type!==0&&$type!==0100000)||$stat['size']!==$expected['size']||
                ($stat['encryption_method']??0)!==0) throw new RuntimeException('release_archive_member_invalid');
            $found[$name]=$i;
        }
        if (count($found)!==count($manifest['members'])) throw new RuntimeException('release_archive_members_missing');
        $free=disk_free_space($stage);
        if ($free!==false&&$free<$total) throw new RuntimeException('release_stage_space_unavailable');
        foreach ($found as $name=>$index) {
            $record=$manifest['members'][$name];$dest=growthUpdatePath($stage,$name,true);
            $in=$zip->getStream($name);$out=@fopen($dest,'x+b');
            if (!$in||!$out) {
                if (is_resource($in)) fclose($in);
                if (is_resource($out)) fclose($out);
                throw new RuntimeException('release_stage_member_unavailable');
            }
            try {
                $hash=hash_init('sha256');$size=0;
                while (!feof($in)) {
                    $chunk=fread($in,65536);
                    if ($chunk===false||($chunk===''&&!feof($in))) throw new RuntimeException('release_archive_read_failed');
                    $n=strlen($chunk);
                    if ($n>$record['size']-$size||fwrite($out,$chunk)!==$n) throw new RuntimeException('release_stage_member_size_or_write_failed');
                    hash_update($hash,$chunk);$size+=$n;
                }
                if ($size!==$record['size']||!hash_equals($record['sha256'],hash_final($hash))||!fflush($out)||!fsync($out))
                    throw new RuntimeException('release_stage_member_digest_mismatch');
                if (!chmod($dest,0600)) throw new RuntimeException('release_stage_member_permission_failed');
            } finally {fclose($in);fclose($out);}
        }
        $result=growthUpdateVerifyTree($stage,$manifest);
        if (!$result['verified']) throw new RuntimeException('release_stage_verification_failed');
        return $result;
    } finally {$zip->close();}
}
function growthUpdateMigrationLineage(array $before,array $after): array {
    foreach ($before['migrations'] as $id=>$digest)
        if (($after['migrations'][$id]??null)!==$digest) throw new RuntimeException('release_migration_lineage_mismatch');
    return array_diff_key($after['migrations'],$before['migrations']);
}
