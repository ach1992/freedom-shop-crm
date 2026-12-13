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
require __DIR__.'/src/entry/owner.php';
