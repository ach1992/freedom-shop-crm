<?php
declare(strict_types=1);
ini_set('display_errors','0');
require_once __DIR__.'/src/runtime_gate.php';
try {growthGateAdmit(__DIR__);}
catch (Throwable $e) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Freedom Shop CRM</title></head><body><h1>Freedom Shop CRM</h1><p>Runtime maintenance or admission unavailable.</p></body></html>';
    exit;
}
require_once __DIR__.'/src/owner_web.php';
$nonce=base64_encode(random_bytes(18));
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$route=growthOwnerRoute($_GET);
$principal=null;$csrf='';$message='';$outcome=null;$request=null;$submitted=[];
try {
    growthOwnerRequireHttps($_SERVER);
    $config=growthConfig(__DIR__.'/config/config.json');
    $owner=growthOwnerDefinition($config);
    if ($owner===null) throw new RuntimeException('owner_web_not_configured');
    growthOwnerSessionStart(__DIR__,$_SERVER);
    $principal=growthOwnerCurrentPrincipal($config,$_SESSION);$csrf=$_SESSION['csrf'];
    $method=$_SERVER['REQUEST_METHOD']??'';
    if (!in_array($method,['GET','POST'],true)) {
        http_response_code(405);header('Allow: GET, POST');throw new RuntimeException('method_not_allowed');
    }
    if ($method==='POST') {
        try {
            growthOwnerCheckCsrf($_SESSION,$_POST['csrf']??null);
            $action=$_POST['web_action']??null;
            if ($action==='login') {
                growthOwnerSignIn($config,$_POST['username']??null,$_POST['password']??null,$_POST['csrf']??null);
                session_write_close();
                header('Location: '.growthOwnerHref($route),true,303);exit;
            }
            if ($principal===null) throw new RuntimeException('authentication_required');
            if ($action==='logout') {
                growthOwnerSignOut($_POST['csrf']??null);
                header('Location: owner.php',true,303);exit;
            }
            session_write_close();
            if ($action==='run_guided') $submitted=$_POST;
            [$request,$outcome]=growthOwnerWebAction($config,$principal,$route,$_POST);
        } catch (Throwable $e) {
            $error=$e instanceof GrowthDispatchFailure?$e->getMessage():growthError($e,'owner_request')['code'];
            if ($error==='owner_csrf_invalid') http_response_code(403);
            elseif ($error==='authentication_required') http_response_code(401);
            $message=growthOwnerNotice($error,true);
            if (($_POST['web_action']??null)==='run_request') $request=growthOwnerConsoleFormState($_POST);
        }
    }
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    if ($principal===null) {
        $content='<h1>Freedom Shop CRM</h1><p class="muted">Sign in with the configured Owner account.</p>'.$message.
            growthOwnerPostStart($route,$csrf,'login').'<label>Username<input name="username" autocomplete="username" required></label><label>Password<input type="password" name="password" autocomplete="current-password" required></label><button>Sign in</button></form>';
        growthOwnerRender($content,null,$csrf,$route,$nonce);
    }
    try {
        $content=match($route['view']) {
            'inbox','history'=>growthOwnerInbox($config,$principal,$route),
            'operation'=>growthOwnerOperationPage($config,$principal,$route,$csrf,$outcome),
            'plan'=>growthOwnerPlanPage($config,$principal,$route,$csrf,$outcome),
            'catalog'=>growthOwnerCatalog($config,$principal,$route,$csrf,$request,$submitted),
            'console'=>growthOwnerConsolePage($config,$principal,$route,$csrf,$request,$outcome),
            'settings'=>growthOwnerSettings($config,$principal,$route,$csrf,$outcome)
        };
        if (in_array($route['view'],['catalog','console'],true)) $content.=growthOwnerResult($outcome);
    } catch (Throwable $e) {$content=growthOwnerNotice(growthError($e,'owner_view')['code'],true);}
    growthOwnerRender($message.$content,$principal,$csrf,$route,$nonce);
} catch (Throwable $e) {
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    if ((int)http_response_code()<400) http_response_code(503);
    growthOwnerRender('<h1>Freedom Shop CRM</h1>'.growthOwnerNotice(growthError($e,'owner_web')['code'],true),null,'',$route,$nonce);
}
