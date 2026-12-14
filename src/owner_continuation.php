<?php
declare(strict_types=1);

// Request-only continuation for explicitly selected read workspaces. Stored
// in the existing authenticated PHP session, not a result cache, capability
// grant, new service or durable operation. Equal contexts share a reference;
// distinct requests remain immutable so tabs and history do not overwrite one
// another. The normal session lifecycle owns retention.
function growthOwnerReadContextEligible(string $command,array $request): bool {
    $descriptor=growthApiCommands()[$command]??null;
    return $descriptor!==null&&($descriptor['authorization']??null)==='read'&&
        growthApiMethods($descriptor)===['GET']&&($request['command']??null)===$command&&
        ($request['method']??null)==='GET';
}
function growthOwnerRememberReadContext(array &$session,string $workspace,string $command,array $request): string {
    if (!growthOwnerReadContextEligible($command,$request)||!is_string($session['owner_proof']??null)||!is_string($session['csrf']??null))
        throw new RuntimeException('owner_continuation_unavailable');
    $context=['workspace'=>$workspace,'request'=>$request];
    $id=hash_hmac('sha256',growthJson($context),$session['csrf']);
    $session['read_contexts'][$id]=$context;
    return $id;
}
function growthOwnerRestoreReadContext(array $session,string $workspace,string $command,string $id): array {
    $context=preg_match('/^[a-f0-9]{64}$/D',$id)?($session['read_contexts'][$id]??null):null;
    if (!is_array($context)||($context['workspace']??null)!==$workspace||
        !is_array($context['request']??null)||!growthOwnerReadContextEligible($command,$context['request']))
        throw new RuntimeException('owner_continuation_unavailable');
    // The caller must dispatch this request using the freshly loaded
    // principal. The reference never authenticates or authorizes an action.
    return $context['request'];
}

