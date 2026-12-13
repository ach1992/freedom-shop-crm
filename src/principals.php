<?php
declare(strict_types=1);

// One installation-owned principal registry; Bearer digests are never returned
// or forwarded to Native. Capabilities and instance bindings are explicit.
const GROWTH_PRINCIPAL_CAPABILITIES=['read','maintain','coordinate'];

/** Shared principal definition for independently authenticated transports. */
function growthPrincipalDefinition(array $config,string $name,array $principal,string $error): array {
    if (trim($name)===''||!is_array($caps=$principal['capabilities']??null)||!array_is_list($caps)||!$caps||
        !is_array($bindings=$principal['instances']??null)||!$bindings)
        throw new RuntimeException($error);
    foreach ($caps as $cap)
        if (!is_string($cap)||!in_array($cap,GROWTH_PRINCIPAL_CAPABILITIES,true))
            throw new RuntimeException($error);
    if (count(array_unique($caps))!==count($caps)) throw new RuntimeException($error);
    foreach ($bindings as $instance=>$binding) {
        if (!array_key_exists($instance,$config['instances'])||!is_array($binding)||
            array_diff(array_keys($binding),['actor','primary']))
            throw new RuntimeException($error);
        if ($binding!==[])
            foreach (['actor','primary'] as $k)
                if (!is_int($binding[$k]??null)||$binding[$k]<=0)
                    throw new RuntimeException($error);
    }
    return ['name'=>$name,'capabilities'=>$caps,'instances'=>$bindings];
}

function growthAuthenticate(array $config,string $token): array {
    $principals=$config['api_principals']??[];
    if (!is_array($principals)) throw new RuntimeException('api_principal_configuration_invalid');
    if (!$principals) throw new RuntimeException('api_not_configured');
    $digest=hash('sha256',$token);$seen=[];$matched=null;
    foreach ($principals as $name=>$principal) {
        if (!is_string($name)||!is_array($principal)||
            array_diff(array_keys($principal),['token_sha256','capabilities','instances'])||
            !is_string($principal['token_sha256']??null)||
            !preg_match('/^[a-f0-9]{64}$/D',$principal['token_sha256'])||
            isset($seen[$principal['token_sha256']]))
            throw new RuntimeException('api_principal_configuration_invalid');
        $definition=growthPrincipalDefinition($config,$name,$principal,'api_principal_configuration_invalid');
        $seen[$principal['token_sha256']]=true;
        if ($token!==''&&hash_equals($principal['token_sha256'],$digest)) $matched=$definition;
    }
    if ($matched===null) throw new RuntimeException('authentication_required');
    return $matched;
}

function growthPrincipalScope(array $config,array $principal,?string $instance,?string $capability): array {
    if ($instance!==null&&!array_key_exists($instance,$config['instances']))
        throw new RuntimeException('unknown_instance');
    if ($instance!==null&&!array_key_exists($instance,$principal['instances']))
        throw new RuntimeException('instance_not_authorized');
    if ($capability!==null&&!in_array($capability,$principal['capabilities'],true))
        throw new RuntimeException('capability_not_authorized');
    if ($capability==='coordinate'&&($instance===null||$principal['instances'][$instance]===[]))
        throw new RuntimeException('capability_not_authorized');
    $config['_coordinate_instances']=in_array('coordinate',$principal['capabilities'],true)?
        array_keys(array_filter($principal['instances'])):[];
    $config['_authorized_instances']=array_keys($principal['instances']);
    $config['_principal_capabilities']=$principal['capabilities'];
    $config['_principal_name']=$principal['name']??null;
    return $config;
}

function growthAuthStatus(Throwable $e): int {
    return match($e->getMessage()) {
        'authentication_required'=>401,
        'unknown_instance'=>400,
        'instance_not_authorized','capability_not_authorized'=>403,
        default=>503
    };
}
