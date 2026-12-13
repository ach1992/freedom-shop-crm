<?php
declare(strict_types=1);

/** Request import is data parsing only: no shell, file read, network request
 * or credential forwarding. All actual requests go through growthDispatchRequest. */
function growthOwnerConsoleCommand(string $name): array {
    return growthApiCommands()[$name]??throw new RuntimeException('unknown_command');
}
function growthOwnerConsoleObject(mixed $value): stdClass {
    if (is_string($value)) $value=json_decode($value,false,512,JSON_THROW_ON_ERROR);
    if (!$value instanceof stdClass) throw new RuntimeException('owner_request_object_required');
    return $value;
}
function growthOwnerConsoleRequest(array $input): array {
    $command=$input['command']??'status';
    if (!is_string($command)) throw new RuntimeException('unknown_command');
    $descriptor=growthOwnerConsoleCommand($command);
    $method=$input['method']??$descriptor['method'];
    if (!is_string($method)||!in_array($method,growthApiMethods($descriptor),true))
        throw new RuntimeException('method_not_allowed');
    $instance=$input['instance']??null;
    if ($instance!==null&&!is_string($instance)) throw new RuntimeException('unknown_instance');
    if ($instance==='') $instance=null;
    $params=[];
    foreach (['days','campaign','query'] as $field) if (isset($input[$field])&&$input[$field]!=='') {
        $value=$input[$field];
        if ($field==='query') $value=growthJson(growthOwnerConsoleObject($value));
        elseif (is_int($value)) $value=(string)$value;
        if (!is_string($value)) throw new RuntimeException('owner_request_parameter_invalid');
        $params[$field]=$value;
    }
    $body=isset($input['body'])&&$input['body']!==''?growthJson(growthOwnerConsoleObject($input['body'])):null;
    return ['command'=>$command,'method'=>$method,'instance'=>$instance,'params'=>$params,'body'=>$body];
}
function growthOwnerConsoleUrl(string $url): array {
    $p=parse_url($url);
    if (!is_array($p)||!in_array(basename($p['path']??''),['api.php','openapi.php'],true))
        throw new RuntimeException('owner_import_not_crm_request');
    parse_str($p['query']??'',$q);
    // URL credentials and unrelated query fields are never retained.
    $result=array_intersect_key($q,array_flip(['command','instance','days','campaign','query']));
    if (basename($p['path'])==='openapi.php') $result['command']='openapi';
    $result['command']??='status';$result['method']='GET';
    return $result;
}
function growthOwnerCurlWords(string $text): array {
    $words=[];$word='';$quote=null;$started=false;$length=strlen($text);
    for ($i=0;$i<$length;$i++) {
        $c=$text[$i];
        if ($quote!==null) {
            if ($c===$quote) {$quote=null;continue;}
            if ($quote==='"'&&$c==='\\'&&$i+1<$length) {
                $next=$text[++$i];
                if ($next==="\n") continue;
                $word.=in_array($next,['"','\\','$','\`'],true)?$next:'\\'.$next;
            } else $word.=$c;
            continue;
        }
        if ($c==="'"||$c==='"') {$quote=$c;$started=true;continue;}
        if ($c==='\\'&&$i+1<$length) {
            $next=$text[++$i];if ($next==="\n") continue;
            $word.=$next;$started=true;continue;
        }
        if (ctype_space($c)) {if ($started) {$words[]=$word;$word='';$started=false;}continue;}
        if (str_contains(';&|<>',$c)) throw new RuntimeException('owner_import_unsupported_curl');
        $word.=$c;$started=true;
    }
    if ($quote!==null) throw new RuntimeException('owner_import_invalid_curl');
    if ($started) $words[]=$word;
    return $words;
}
function growthOwnerConsoleCurl(string $text): array {
    $words=growthOwnerCurlWords($text);
    if (array_shift($words)!=='curl') throw new RuntimeException('owner_import_invalid_curl');
    $url=null;$body=null;$method=null;
    for ($i=0;$i<count($words);$i++) {
        $w=$words[$i];$attached=null;
        if (preg_match('/^(--(?:request|url|header|user|data|data-raw|data-binary|json))=(.*)$/sD',$w,$m)||
            preg_match('/^(-[XHud])(.+)$/sD',$w,$m)) { $w=$m[1];$attached=$m[2]; }
        if (in_array($w,['-s','-S','-sS','--silent','--show-error','--fail','--fail-with-body'],true)) continue;
        if (in_array($w,['-X','--request','--url','-H','--header','-u','--user','-d','--data','--data-raw','--data-binary','--json'],true)) {
            $v=$attached??($words[++$i]??throw new RuntimeException('owner_import_invalid_curl'));
            if (in_array($w,['-H','--header','-u','--user'],true)) continue;
            if (in_array($w,['-X','--request'],true)) {$method=strtoupper($v);continue;}
            if ($w==='--url') {$url=$v;continue;}
            if ($body!==null||str_starts_with($v,'@')) throw new RuntimeException('owner_import_unsupported_curl');
            $body=$v;continue;
        }
        if (str_starts_with($w,'-')||$url!==null) throw new RuntimeException('owner_import_unsupported_curl');
        $url=$w;
    }
    if ($url===null) throw new RuntimeException('owner_import_invalid_curl');
    $r=growthOwnerConsoleUrl($url);$r['method']=$method??($body!==null?'POST':'GET');
    if ($body!==null) $r['body']=$body;
    return growthOwnerConsoleRequest($r);
}
function growthOwnerConsoleImport(string $text,array $defaults=[]): array {
    $text=trim($text);
    if ($text==='') throw new RuntimeException('owner_import_empty');
    if (str_starts_with($text,'{')) {
        $input=(array)growthOwnerConsoleObject($text);
        if (isset($input['command'])) {
            // Only request fields are copied; credentials/headers are dropped.
            $input=array_intersect_key($input,array_flip(['command','method','instance','days','campaign','query','body','params']));
            if (isset($input['params'])) {
                $params=(array)growthOwnerConsoleObject($input['params']);
                $input+=array_intersect_key($params,array_flip(['days','campaign','query']));
                unset($input['params']);
            }
            return growthOwnerConsoleRequest($input);
        }
        $d=$defaults;
        if (($d['command']??'')==='') unset($d['command']);
        $command=$d['command']??(isset($input['operation'])?'campaign_operations':'operations');
        if (($d['method']??'')==='') unset($d['method']);
        $method=$d['method']??growthOwnerConsoleCommand($command)['method'];
        if (!isset($d['method'])&&$command==='operations'&&is_string($input['action']??null)) $method=growthIntentMethod($input);
        $d['command']=$command;$d['method']=$method;
        $d[$method==='GET'?'query':'body']=json_decode($text,false,512,JSON_THROW_ON_ERROR);
        return growthOwnerConsoleRequest($d);
    }
    if (preg_match('/^curl(?:\s|$)/',$text)) return growthOwnerConsoleCurl($text);
    return growthOwnerConsoleRequest(growthOwnerConsoleUrl($text));
}
function growthOwnerConsoleRun(array $config,array $principal,array $r): array {
    // A normal commercial mutation preview creates a durable operation
    // rather than an ephemeral preview in the Owner's working inbox.
    if ($r['command']==='campaign_operations'&&$r['method']==='POST'&&$r['body']!==null) {
        $q=growthOperationInput($r['body']);
        if (growthIntentIsPreview($q)) {
            $r['command']='operations';
            $r['body']=growthJson(['action'=>'prepare','request'=>growthOwnerConsoleObject($r['body'])]);
        }
    }
    return growthDispatchRequest($config,$principal,$r['command'],$r['instance'],$r['method'],$r['params'],$r['body'],'web');
}
