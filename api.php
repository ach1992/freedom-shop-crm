<?php
declare(strict_types=1);

// Shared public CRM API dispatcher. Configuration and native source
// paths are selected by the installation, never by an HTTP caller.
ini_set('display_errors','0');
require_once __DIR__.'/src/runtime_gate.php';
try {growthGateAdmit(__DIR__);}
catch (Throwable $e) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode(growthGateError($e),JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
require __DIR__.'/src/entry/api.php';
