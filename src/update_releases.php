<?php
declare(strict_types=1);

require_once __DIR__.'/update_package.php';

/** Product identity, not an installation-specific URL or credential.
 * Release and asset identities come from this public repository. */
const GROWTH_RELEASE_API='https://api.github.com/repositories/1494598954';

function growthReleaseStable(mixed $row): bool {
    return is_array($row)&&growthUpdateVersion($row['tag_name']??null)&&
        ($row['draft']??null)===false&&($row['prerelease']??null)===false&&
        is_string($row['published_at']??null)&&$row['published_at']!=='';
}
function growthReleaseSelect(array $rows,?string $installed=null): ?array {
    if ($installed!==null&&!growthUpdateVersion($installed)) throw new RuntimeException('installed_release_version_invalid');
    $seen=[];$selected=null;
    foreach ($rows as $row) {
        if (!growthReleaseStable($row)) continue;
        $tag=$row['tag_name'];
        if (!is_int($row['id']??null)||$row['id']<=0||isset($seen[$tag]))
            throw new RuntimeException('release_catalog_identity_conflict');
        $seen[$tag]=true;
        if ($installed!==null&&version_compare(substr($tag,1),substr($installed,1),'<='))
            continue;
        if ($selected===null||version_compare(substr($tag,1),substr($selected['tag_name'],1),'>'))
            $selected=$row;
    }
    return $selected;
}
function growthReleasePin(array $row,string $commit,?string $tree=null): array {
    if (!growthReleaseStable($row)||!is_int($row['id']??null)||$row['id']<=0||
        !growthUpdateDigest($commit,40)||($tree!==null&&!growthUpdateDigest($tree,40))||!is_array($row['assets']??null))
        throw new RuntimeException('release_identity_invalid');
    $assets=[];$used=[];
    foreach (growthUpdateAssetNames($row['tag_name']) as $kind=>$name) {
        $matches=array_values(array_filter($row['assets'],fn($a)=>is_array($a)&&($a['name']??null)===$name));
        if (count($matches)!==1) throw new RuntimeException('release_asset_missing_or_ambiguous');
        $a=$matches[0];$digest=$a['digest']??null;
        if (($a['state']??null)!=='uploaded'||!is_int($a['id']??null)||$a['id']<=0||
            isset($used[$a['id']])||!is_int($a['size']??null)||$a['size']<=0||
            ($digest!==null&&(!is_string($digest)||!preg_match('/^sha256:[a-f0-9]{64}$/D',$digest))))
            throw new RuntimeException('release_asset_identity_invalid');
        $used[$a['id']]=true;
        $assets[$kind]=['id'=>$a['id'],'name'=>$name,'size'=>$a['size'],'sha256'=>$digest===null?null:substr($digest,7)];
    }
    return ['repository_id'=>1494598954,'release_id'=>$row['id'],'version'=>$row['tag_name'],'commit'=>$commit,
        'tree'=>$tree,'published_at'=>$row['published_at'],'assets'=>$assets];
}
function growthReleaseChecksums(array $pin,string $raw): array {
    $sums=[];
    foreach (preg_split('/\R/',$raw) as $line) {
        if ($line==='') continue;
        if (!preg_match('/^([a-f0-9]{64})[ \t]+\*?([A-Za-z0-9_.-]+)$/D',$line,$m)||isset($sums[$m[2]]))
            throw new RuntimeException('release_checksums_invalid');
        $sums[$m[2]]=$m[1];
    }
    foreach (['archive','manifest'] as $kind) {
        $a=$pin['assets'][$kind];$sha=$sums[$a['name']]??null;
        if (!growthUpdateDigest($sha)||($a['sha256']!==null&&!hash_equals($a['sha256'],$sha)))
            throw new RuntimeException('release_checksums_mismatch');
        $pin['assets'][$kind]['sha256']=$sha;
    }
    return $pin;
}
function growthReleaseVerifyAsset(string $path,array $asset): void {
    clearstatcache(true,$path);
    if (!is_file($path)||filesize($path)!==$asset['size']||
        ($asset['sha256']!==null&&!hash_equals($asset['sha256'],(string)hash_file('sha256',$path))))
        throw new RuntimeException('release_asset_verification_failed');
}
function growthReleaseVerifyManifest(string $raw,array $pin): array {
    $m=growthUpdateManifest($raw,$pin['assets']['manifest']['sha256'],$pin['version'],$pin['commit']);
    if (($pin['tree']!==null&&$pin['tree']!==$m['tree'])||
        $m['archive']['name']!==$pin['assets']['archive']['name']||
        $m['archive']['size']!==$pin['assets']['archive']['size']||
        $m['archive']['sha256']!==$pin['assets']['archive']['sha256'])
        throw new RuntimeException('release_manifest_asset_mismatch');
    return $m;
}
function growthReleaseTrustedUrl(string $url): bool {
    $p=parse_url($url);
    return is_array($p)&&($p['scheme']??null)==='https'&&!isset($p['user'])&&!isset($p['pass'])&&!isset($p['fragment'])&&
        (!isset($p['port'])||$p['port']===443)&&
        in_array($p['host']??'',['api.github.com','github.com','release-assets.githubusercontent.com',
            'objects.githubusercontent.com','github-releases.githubusercontent.com'],true);
}
/** Stream only official HTTPS responses. No external caller supplies a
 * URL; normal GitHub asset redirects are checked before requesting. */
function growthReleaseRequest(string $url,$output,?int $size=null): void {
    if (!extension_loaded('curl')) throw new RuntimeException('release_curl_unavailable');
    $visited=[];
    do {
        if (!growthReleaseTrustedUrl($url)||isset($visited[$url])) throw new RuntimeException('release_redirect_invalid');
        $visited[$url]=true;
        if (!ftruncate($output,0)||!rewind($output)) throw new RuntimeException('release_download_storage_unavailable');
        $curl=curl_init($url);
        if ($curl===false) throw new RuntimeException('release_curl_unavailable');
        $written=0;$tooLarge=false;
        curl_setopt_array($curl,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_USERAGENT=>'Freedom-Shop-CRM-Updater',
            CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_LOW_SPEED_LIMIT=>1,CURLOPT_LOW_SPEED_TIME=>60,
            CURLOPT_HTTPHEADER=>['Accept: '.($size===null?'application/vnd.github+json':'application/octet-stream'),
                'X-GitHub-Api-Version: 2022-11-28'],
            CURLOPT_WRITEFUNCTION=>static function($h,string $bytes)use($output,$size,&$written,&$tooLarge):int {
                $n=strlen($bytes);
                if ($size!==null&&$n>$size-$written) {$tooLarge=true;return 0;}
                $w=fwrite($output,$bytes);if ($w===false) return 0;
                $written+=$w;return $w;
            }]);
        $ok=curl_exec($curl);$code=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        $redirect=(string)curl_getinfo($curl,CURLINFO_REDIRECT_URL);$errno=curl_errno($curl);
        unset($curl);
        if ($code>=300&&$code<400&&$redirect!=='') {$url=$redirect;continue;}
        if ($tooLarge||($size!==null&&$written!==$size&&$code===200))
            throw new RuntimeException('release_asset_size_mismatch');
        if ($ok===false||$code!==200)
            throw new RuntimeException('release_github_http_'.$code.'_curl_'.$errno);
        if (!fflush($output)) throw new RuntimeException('release_download_flush_failed');
        return;
    } while (true);
}
function growthReleaseJson(string $suffix): array {
    $fp=tmpfile();
    if (!$fp) throw new RuntimeException('release_download_storage_unavailable');
    try {
        growthReleaseRequest(GROWTH_RELEASE_API.$suffix,$fp);
        rewind($fp);$raw=stream_get_contents($fp);
        if (!is_string($raw)) throw new RuntimeException('release_github_response_unavailable');
        $value=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($value)) throw new RuntimeException('release_github_response_invalid');
        return $value;
    } finally {fclose($fp);}
}
function growthReleaseCatalog(?string $installed=null): ?array {
    $rows=[];
    for ($page=1;;$page++) {
        $part=growthReleaseJson('/releases?per_page=100&page='.$page);
        if (!array_is_list($part)) throw new RuntimeException('release_catalog_invalid');
        array_push($rows,...$part);
        if (count($part)<100) break;
    }
    return growthReleaseSelect($rows,$installed);
}
/** Resolve the exact tag, including annotated tags, and verify its tree.
 * target_commitish may be a mutable branch; it is not commit evidence. */
function growthReleaseTagIdentity(string $version): array {
    if (!growthUpdateVersion($version)) throw new RuntimeException('release_version_invalid');
    $ref=growthReleaseJson('/git/ref/tags/'.rawurlencode($version));
    if (($ref['ref']??null)!=='refs/tags/'.$version||!is_array($ref['object']??null))
        throw new RuntimeException('release_tag_identity_invalid');
    $object=$ref['object'];$seen=[];
    while (($object['type']??null)==='tag') {
        $sha=$object['sha']??null;
        if (!growthUpdateDigest($sha,40)||isset($seen[$sha])) throw new RuntimeException('release_tag_identity_invalid');
        $seen[$sha]=true;$tag=growthReleaseJson('/git/tags/'.$sha);
        if (($tag['sha']??null)!==$sha||!is_array($tag['object']??null)) throw new RuntimeException('release_tag_identity_invalid');
        $object=$tag['object'];
    }
    $commit=$object['sha']??null;
    if (($object['type']??null)!=='commit'||!growthUpdateDigest($commit,40)) throw new RuntimeException('release_tag_identity_invalid');
    $row=growthReleaseJson('/git/commits/'.$commit);
    if (($row['sha']??null)!==$commit||!growthUpdateDigest($row['tree']['sha']??null,40))
        throw new RuntimeException('release_commit_identity_invalid');
    return ['commit'=>$commit,'tree'=>$row['tree']['sha']];
}
function growthReleaseResolve(int $id): array {
    if ($id<=0) throw new RuntimeException('release_identity_invalid');
    $row=growthReleaseJson('/releases/'.$id);
    if (($row['id']??null)!==$id||!growthReleaseStable($row)) throw new RuntimeException('release_identity_changed');
    $tag=growthReleaseTagIdentity($row['tag_name']);
    return growthReleasePin($row,$tag['commit'],$tag['tree']);
}
/** Download a pinned asset into a caller-owned private operation directory.
 * Exclusive creation prevents reinterpreting a partial file as verified. */
function growthReleaseDownload(array $asset,string $dir): string {
    if (realpath($dir)!==$dir||!is_dir($dir)||((fileperms($dir)&077)!==0))
        throw new RuntimeException('release_download_storage_unavailable');
    $path=$dir.'/'.$asset['name'];
    if (!is_int($asset['id']??null)||$asset['id']<=0||!preg_match('/^[A-Za-z0-9_.-]+$/D',$asset['name'])||
        !is_int($asset['size']??null)||$asset['size']<=0)
        throw new RuntimeException('release_asset_identity_invalid');
    $fp=@fopen($path,'x+b');
    if (!$fp) throw new RuntimeException('release_download_destination_exists');
    try {
        if (!chmod($path,0600)) throw new RuntimeException('release_download_permission_failed');
        growthReleaseRequest(GROWTH_RELEASE_API.'/releases/assets/'.$asset['id'],$fp,$asset['size']);
        if (!fsync($fp)) throw new RuntimeException('release_download_flush_failed');
        growthReleaseVerifyAsset($path,$asset);
        return $path;
    } finally {fclose($fp);}
}
/** A later read may supply a digest previously absent from GitHub's
 * metadata, but it must never reinterpret the chosen release or assets. */
function growthReleaseAssertSame(array $expected,array $actual): void {
    foreach (['repository_id','release_id','version','commit','tree','published_at'] as $field)
        if (($actual[$field]??null)!==($expected[$field]??null))
            throw new RuntimeException('release_identity_changed');
    foreach (['archive','manifest','sums'] as $kind) {
        $a=$actual['assets'][$kind]??[];$b=$expected['assets'][$kind]??[];
        foreach (['id','name','size'] as $field)
            if (($a[$field]??null)!==($b[$field]??null))
                throw new RuntimeException('release_identity_changed');
        if (($a['sha256']??null)!==null&&($b['sha256']??null)!==null&&$a['sha256']!==$b['sha256'])
            throw new RuntimeException('release_identity_changed');
    }
}
function growthReleaseFetch(int $id,string $dir,bool $archive=true,?array $expected=null): array {
    $pin=growthReleaseResolve($id);
    if ($expected!==null) growthReleaseAssertSame($expected,$pin);
    $sums=growthReleaseDownload($pin['assets']['sums'],$dir);
    $pin=growthReleaseChecksums($pin,(string)file_get_contents($sums));
    $manifestPath=growthReleaseDownload($pin['assets']['manifest'],$dir);
    $raw=file_get_contents($manifestPath);
    if (!is_string($raw)) throw new RuntimeException('release_manifest_unavailable');
    $manifest=growthReleaseVerifyManifest($raw,$pin);
    $zip=$archive?growthReleaseDownload($pin['assets']['archive'],$dir):null;
    // Re-read the official catalog identity after downloading. Tag/asset
    // replacement is a new release selection, not the same operation.
    $actual=growthReleaseResolve($id);
    growthReleaseAssertSame($pin,$actual);
    if ($expected!==null) growthReleaseAssertSame($expected,$pin);
    return ['release'=>$pin,'manifest'=>$manifest,'manifest_raw'=>$raw,'archive'=>$zip];
}
