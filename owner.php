<?php
declare(strict_types=1);
ini_set('display_errors','0');
require_once __DIR__.'/src/runtime_gate.php';
try {growthGateAdmit(__DIR__);}
catch (Throwable $e) {
    if ($e instanceof RuntimeException&&$e->getMessage()==='runtime_maintenance_in_progress') {
        try {
            $root=__DIR__;$dir=growthGateDirectory($root);
            $marker=$dir===null?null:growthGateReadState($dir,'activation.pending');
            if (($marker['kind']??null)==='update_release') {
                $control=growthGateUpdateControlRoot($root,true);
                if ($control!==$root) {
                    $GLOBALS['growth_update_recovery_view']=true;
                    require $control.'/src/update_owner_recovery.php';
                }
            }
        } catch(Throwable) {}
    }
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Freedom Shop CRM</title></head><body><h1>Freedom Shop CRM</h1><p>Runtime maintenance or admission unavailable.</p></body></html>';
    exit;
}
require __DIR__.'/src/entry/owner.php';
