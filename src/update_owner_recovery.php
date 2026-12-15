<?php
declare(strict_types=1);

/** Loaded only by the stable Owner entry after exact control-tree
 * verification. Reuse the same session, shell and update actions; no
 * business dispatcher action is admitted during writer drain. */
if (PHP_SAPI==='cli'||!isset($root,$control)||!($GLOBALS['growth_update_recovery_view']??false)) {
    http_response_code(404);exit;
}
require_once __DIR__.'/owner_web.php';
$nonce=base64_encode(random_bytes(18));$route=['view'=>'settings','section'=>'updates'];
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$principal=null;$csrf='';$message='';
try {
    growthOwnerRequireHttps($_SERVER);
    $config=growthConfig($root.'/config/config.json');
    if (growthOwnerDefinition($config)===null) throw new RuntimeException('owner_web_not_configured');
    growthOwnerSessionStart($root,$_SERVER);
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
                session_write_close();header('Location: '.growthOwnerHref($route),true,303);exit;
            }
            if ($principal===null) throw new RuntimeException('authentication_required');
            if ($action==='logout') {
                growthOwnerSignOut($_POST['csrf']??null);
                header('Location: '.growthOwnerHref($route),true,303);exit;
            }
            session_write_close();
            growthOwnerUpdateAction($root,$config,$principal,$_POST,true);
        } catch(Throwable $e) {
            $code=growthError($e,'owner_update')['code'];
            if (in_array($code,['owner_csrf_invalid','capability_not_authorized'],true)) http_response_code(403);
            elseif ($code==='authentication_required') http_response_code(401);
            $message=growthOwnerNotice($code,true);
        }
    }
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    if ($principal===null) {
        $content='<h1>Freedom Shop CRM</h1><p class="muted">Sign in to view update progress.</p>'.$message.
            growthOwnerPostStart($route,$csrf,'login').'<label>Username<input name="username" autocomplete="username" required></label><label>Password<input type="password" name="password" autocomplete="current-password" required></label><button>Sign in</button></form>';
        growthOwnerRender($content,null,$csrf,$route,$nonce);
    }
    $diagnostic=$GLOBALS['growth_update_recovery_error']??null;
    if (is_string($diagnostic)&&$diagnostic!=='runtime_maintenance_in_progress') $message.=growthOwnerNotice($diagnostic,true);
    growthOwnerRender('<h1>Settings</h1>'.$message.
        growthOwnerUpdateSection($root,$config,$principal,$csrf,null,true,
            is_string($diagnostic)&&$diagnostic!=='runtime_maintenance_in_progress'?$diagnostic:null),$principal,$csrf,$route,$nonce);
} catch(Throwable $e) {
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    http_response_code(503);
    growthOwnerRender('<h1>Freedom Shop CRM</h1>'.growthOwnerNotice(growthError($e,'owner_update')['code'],true),null,'',$route,$nonce);
}
