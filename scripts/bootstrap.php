<?php
declare(strict_types=1);

// Run from a separately extracted, trusted target package, never HTTP.
if (PHP_SAPI!=='cli') {http_response_code(404);exit(1);}
ini_set('display_errors','stderr');
require_once __DIR__.'/../src/update_bootstrap.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
try {
    if ($argc!==8) throw new RuntimeException('usage_php_bootstrap_root_config_predecessor_manifest_sha_target_manifest_sha_archive');
    [$script,$root,$configPath,$previousPath,$previousSha,$targetPath,$targetSha,$archive]=$argv;
    $root=realpath($root);$configPath=realpath($configPath);
    if ($root===false||$configPath===false) throw new RuntimeException('update_bootstrap_path_invalid');
    $previousRaw=@file_get_contents($previousPath);$targetRaw=@file_get_contents($targetPath);
    if ($previousRaw===false||$targetRaw===false) throw new RuntimeException('release_manifest_unavailable');
    $result=['ok'=>true]+growthUpdateBootstrap($root,$configPath,$previousRaw,$previousSha,$targetRaw,$targetSha,$archive);
} catch(Throwable $e) {$result=['ok'=>false,'error'=>growthError($e,'legacy_bootstrap')];}
echo growthJson(['format_version'=>GROWTH_FORMAT]+$result).PHP_EOL;
exit($result['ok']?0:1);
