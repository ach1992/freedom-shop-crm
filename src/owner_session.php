<?php
declare(strict_types=1);

require_once __DIR__.'/principals.php';

/** A distinct installation-owned browser principal. Existing API clients
 * do not need a web login; an omitted web configuration enables nothing. */
function growthOwnerDefinition(array $config): ?array {
    $owner=$config['owner_web']??null;
    if ($owner===null) return null;
    $error='owner_web_configuration_invalid';
    if (!is_array($owner)||array_diff(array_keys($owner),['username','password_hash','capabilities','instances','public_url'])||
        !is_string($owner['username']??null)||trim($owner['username'])===''||
        !is_string($owner['password_hash']??null)||password_get_info($owner['password_hash'])['algoName']==='unknown')
        throw new RuntimeException($error);
    $url=$owner['public_url']??null;
    if ($url!==null) {
        $parsed=is_string($url)?parse_url($url):false;
        if (!is_array($parsed)||($parsed['scheme']??null)!=='https'||!isset($parsed['host'],$parsed['path'])||
            basename($parsed['path'])!=='owner.php'||isset($parsed['user'])||isset($parsed['pass'])||
            isset($parsed['query'])||isset($parsed['fragment'])||preg_match('/[\x00-\x20\x7f]/',$url))
            throw new RuntimeException($error);
    }
    return ['principal'=>growthPrincipalDefinition($config,$owner['username'],$owner,$error),
        'password_hash'=>$owner['password_hash'],'public_url'=>$url];
}
function growthOwnerPublicReference(array $config,string $instance,string $id,bool $plan=false): ?string {
    $url=growthOwnerDefinition($config)['public_url']??null;
    if ($url===null) return null;
    return $url.'?'.http_build_query(['view'=>$plan?'plan':'operation','instance'=>$instance,
        $plan?'plan_id':'operation_id'=>$id],'','&',PHP_QUERY_RFC3986);
}
function growthOwnerLoginProof(array $owner): string {
    return hash('sha256',json_encode([$owner['principal']['name'],$owner['password_hash']],JSON_THROW_ON_ERROR));
}
/** Session data identifies the login, never a cached capability grant.
 * Every protected action reloads the current installation configuration. */
function growthOwnerCurrentPrincipal(array $config,array $session): ?array {
    $owner=growthOwnerDefinition($config);
    if ($owner===null||!is_string($session['owner_proof']??null)||
        !hash_equals(growthOwnerLoginProof($owner),$session['owner_proof'])) return null;
    return $owner['principal'];
}
function growthOwnerAuthenticate(array $config,mixed $username,mixed $password): array {
    $owner=growthOwnerDefinition($config);
    if ($owner===null||!is_string($username)||!is_string($password))
        throw new RuntimeException('authentication_required');
    // Verify the configured password even when the username differs.
    $valid=password_verify($password,$owner['password_hash']);
    if (!$valid||!hash_equals($owner['principal']['name'],$username))
        throw new RuntimeException('authentication_required');
    return $owner;
}
function growthOwnerRequireHttps(array $server): void {
    // Trust only the web server's HTTPS indication, not forwarded headers
    // supplied directly by a client. Terminating proxies set this at origin.
    if (!in_array(strtolower((string)($server['HTTPS']??'')),['on','1'],true))
        throw new RuntimeException('owner_https_required');
}
function growthOwnerCookiePath(array $server): string {
    $script=$server['SCRIPT_NAME']??'/owner.php';
    if (!is_string($script)||!str_starts_with($script,'/')||str_contains($script,'\\')||
        preg_match('/[\x00-\x20\x7f;,]/',$script))
        throw new RuntimeException('owner_session_unavailable');
    return rtrim(dirname($script),'/').'/';
}
function growthOwnerSessionStart(string $root,array $server): void {
    growthOwnerRequireHttps($server);
    if (session_status()!==PHP_SESSION_NONE) throw new RuntimeException('owner_session_unavailable');
    $name='CRMOWNER'.substr(hash('sha256',$root),0,16);
    session_cache_limiter('');
    if (session_name($name)===false||ini_set('session.use_strict_mode','1')===false||
        ini_set('session.use_only_cookies','1')===false||ini_set('session.use_trans_sid','0')===false||
        !session_set_cookie_params(['lifetime'=>0,'path'=>growthOwnerCookiePath($server),'domain'=>'',
            'secure'=>true,'httponly'=>true,'samesite'=>'Lax'])||!session_start())
        throw new RuntimeException('owner_session_unavailable');
    if (!is_string($_SESSION['csrf']??null)||!preg_match('/^[a-f0-9]{64}$/D',$_SESSION['csrf']))
        $_SESSION['csrf']=bin2hex(random_bytes(32));
}
function growthOwnerCheckCsrf(array $session,mixed $token): void {
    if (!is_string($token)||!is_string($session['csrf']??null)||!hash_equals($session['csrf'],$token))
        throw new RuntimeException('owner_csrf_invalid');
}
function growthOwnerSignIn(array $config,mixed $username,mixed $password,mixed $csrf): array {
    growthOwnerCheckCsrf($_SESSION,$csrf);
    $owner=growthOwnerAuthenticate($config,$username,$password);
    if (!session_regenerate_id(true)) throw new RuntimeException('owner_session_unavailable');
    $_SESSION=['owner_proof'=>growthOwnerLoginProof($owner),'csrf'=>bin2hex(random_bytes(32))];
    return $owner['principal'];
}
function growthOwnerSignOut(mixed $csrf): void {
    growthOwnerCheckCsrf($_SESSION,$csrf);
    $_SESSION=[];
    $cookie=session_get_cookie_params();
    if (!setcookie(session_name(),'',[
        'expires'=>1,'path'=>$cookie['path'],'domain'=>$cookie['domain'],
        'secure'=>true,'httponly'=>true,'samesite'=>'Lax'
    ])||!session_destroy()) throw new RuntimeException('owner_session_unavailable');
}
