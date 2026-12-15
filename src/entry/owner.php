<?php
declare(strict_types=1);

if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
require_once dirname(__DIR__).'/owner_web.php';
$nonce=base64_encode(random_bytes(18));
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$route=growthOwnerRoute($_GET);
$principal=null;$csrf='';$message='';$outcome=null;$request=null;$submitted=[];$requestFailed=false;
try {
    growthOwnerRequireHttps($_SERVER);
    $config=growthConfig(dirname(__DIR__,2).'/config/config.json');
    $owner=growthOwnerDefinition($config);
    if ($owner===null) throw new RuntimeException('owner_web_not_configured');
    growthOwnerSessionStart(dirname(__DIR__,2),$_SERVER);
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
            if (in_array($action,['run_guided','run_workspace'],true)||($action==='run_request'&&$route['view']==='campaigns')) $submitted=$_POST;
            $prepared=null;
            if ($route['view']==='customers'&&growthOwnerWorkspaceCommand($route)==='customers'&&
                in_array($action,['run_workspace','run_request'],true)) {
                unset($route['return_context']);
                $prepared=growthOwnerWebRequest($route,$_POST);
                if ($prepared!==null&&growthOwnerReadContextEligible('customers',$prepared)) {
                    // Save the exact read request while this login's session
                    // is locked; release it before any database/source work.
                    $route['return_context']=growthOwnerRememberReadContext($_SESSION,'customers','customers',$prepared);
                }
            }
            if (!session_write_close()) throw new RuntimeException('owner_session_unavailable');
            [$request,$outcome]=growthOwnerWebAction($config,$principal,$route,$_POST,$prepared);
        } catch (Throwable $e) {
            $error=$e instanceof GrowthDispatchFailure?$e->getMessage():growthError($e,'owner_request')['code'];
            if ($error==='owner_csrf_invalid') http_response_code(403);
            elseif ($error==='authentication_required') http_response_code(401);
            $message=growthOwnerNotice($error,true);$requestFailed=true;
            if (($_POST['web_action']??null)==='run_request') $request=growthOwnerConsoleFormState($_POST);
        }
    }
    if ($method==='GET'&&$principal!==null&&$route['view']==='customers'&&
        growthOwnerWorkspaceCommand($route)==='customers'&&isset($route['return_context'])) {
        try {
            $request=growthOwnerRestoreReadContext($_SESSION,'customers','customers',$route['return_context']);
            if (!session_write_close()) throw new RuntimeException('owner_session_unavailable');
            $outcome=growthOwnerConsoleRun($config,$principal,$request)['body'];
        } catch (Throwable $e) {
            $error=$e instanceof GrowthDispatchFailure?$e->getMessage():growthError($e,'owner_request')['code'];
            $message=growthOwnerNotice($error,true);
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
            'overview','customers','campaigns','analytics','opportunities'=>growthOwnerWorkspace($config,$principal,$route,$csrf,$request,$outcome,$submitted,$requestFailed),
            'inbox','history'=>growthOwnerInbox($config,$principal,$route),
            'operation'=>growthOwnerOperationPage($config,$principal,$route,$csrf,$outcome),
            'plan'=>growthOwnerPlanPage($config,$principal,$route,$csrf,$outcome),
            'catalog'=>growthOwnerCatalog($config,$principal,$route,$csrf,$request,$submitted),
            'console'=>growthOwnerConsolePage($config,$principal,$route,$csrf,$request,$outcome),
            'settings'=>growthOwnerSettings($config,$principal,$route,$csrf,$outcome)
        };
        if ($route['view']==='catalog') $content.=growthOwnerResult($outcome,$csrf);
    } catch (Throwable $e) {$content=growthOwnerNotice(growthError($e,'owner_view')['code'],true);}
    growthOwnerRender($message.$content,$principal,$csrf,$route,$nonce);
} catch (Throwable $e) {
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    if ((int)http_response_code()<400) http_response_code(503);
    growthOwnerRender('<h1>Freedom Shop CRM</h1>'.growthOwnerNotice(growthError($e,'owner_web')['code'],true),null,'',$route,$nonce);
}
