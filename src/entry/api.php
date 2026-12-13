<?php
declare(strict_types=1);

if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
require_once dirname(__DIR__).'/dispatch.php';

function growthHttpReply(int $status,array $result): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo growthJson($result).PHP_EOL;
    exit;
}

function growthHttpError(int $status,string $code,string $stage='request'): never {
    if ($status===401) header('WWW-Authenticate: Bearer');
    growthHttpReply($status,['format_version'=>GROWTH_FORMAT,'ok'=>false,
        'error'=>['stage'=>$stage,'code'=>$code]]);
}

$auth=$_SERVER['HTTP_AUTHORIZATION']??'';
if (!is_string($auth) || !preg_match('/^Bearer ([^\s]+)$/iD',$auth,$matches))
    growthHttpError(401,'authentication_required','auth');

try {
    $config=growthConfig(dirname(__DIR__,2).'/config/config.json');
    try {$principal=growthAuthenticate($config,$matches[1]);}
    catch (RuntimeException $e) {growthHttpError(growthAuthStatus($e),$e->getMessage(),'auth');}
    $command=$_GET['command']??'status';
    $selected=$_GET['instance']??null;
    $method=$_SERVER['REQUEST_METHOD']??'';
    $result=growthDispatchRequest($config,$principal,$command,$selected,$method,$_GET,
        $method==='POST'?file_get_contents('php://input'):null);
    $body=$result['body'];
    if ($command==='status'&&($body['ok']??false)) {
        // Preserve ordinary authenticated status behavior even if the
        // private updater evidence cannot be recorded on this request.
        try {
            require_once dirname(__DIR__).'/update_operation.php';
            growthUpdateRecordWeb(dirname(__DIR__,2),$config,'api');
        } catch(Throwable) {}
    }
    // The dedicated document endpoint retains its raw OpenAPI response.
    if ($command==='openapi'&&($body['ok']??false)) $body=$body['document'];
    growthHttpReply($result['status'],$body);
} catch (GrowthDispatchFailure $error) {
    if ($error->allow) header('Allow: '.implode(', ',$error->allow));
    growthHttpError($error->status,$error->getMessage(),$error->stage);
} catch (Throwable $error) {
    // Do not expose configuration details or underlying exception text.
    growthHttpError(503,'api_unavailable','application');
}
