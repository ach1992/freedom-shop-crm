<?php
declare(strict_types=1);

// Structured mode returns an error identity without dumping native exception
// messages, credentials, SQL or stack traces into the operator's JSON.
function growthInstallGeneratorErrorHandler(): void {
    set_exception_handler(static function (Throwable $error): void {
        $message=$error->getMessage();
        $code=$error instanceof LogicException || $error instanceof RuntimeException ?
            (preg_match('/^[a-z][a-z0-9_]*$/D',$message)?$message:'native_compile_exception'):'native_compile_exception';
        echo json_encode(['error'=>['code'=>$code,'type'=>get_class($error),
            'file'=>basename($error->getFile()),'line'=>$error->getLine()]],JSON_THROW_ON_ERROR).PHP_EOL;
        exit(1);
    });
}

// Compiled queries, fingerprints and explicitly requested private projections
// cross the native PHP process boundary. Generators do not load credentials.
function growthNativeIncludedFiles(): array {
    // PHP reports resolved include paths. Bind them to the configured
    // native src tree, including installations that share it via a
    // directory symlink; retain the same relative src/... identities.
    $source=realpath(getcwd().DIRECTORY_SEPARATOR.'src');
    if ($source===false) throw new RuntimeException('native_source_missing');
    $prefix=$source.DIRECTORY_SEPARATOR;
    $native=[];
    foreach (get_included_files() as $file) {
        if (str_starts_with($file,$prefix)) {
            $hash=hash_file('sha256',$file);
            if ($hash===false) throw new RuntimeException('native_fingerprint_failed');
            $native['src/'.substr($file,strlen($prefix))]=$hash;
        }
    }
    ksort($native);
    if (!$native) throw new RuntimeException('native_source_missing');
    return $native;
}
function growthQueryBundle(array $queries,array $projection=[]): void {
    echo json_encode(['queries'=>$queries,'native_files'=>growthNativeIncludedFiles()]+$projection,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
}
