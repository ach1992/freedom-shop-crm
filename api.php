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
require_once __DIR__.'/src/application.php';

function growthHttpReply(int $status,array $result): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo growthJson($result).PHP_EOL;
    exit;
}

function growthHttpError(int $status,string $code,string $stage='request'): never {
    if ($status===401) header('WWW-Authenticate: Bearer');
    growthHttpReply($status,['format_version'=>GROWTH_FORMAT,'ok'=>false,
        'error'=>['stage'=>$stage,'code'=>$code]]);
}

$auth=$_SERVER['HTTP_AUTHORIZATION']??'';
if (!is_string($auth) || !preg_match('/^Bearer ([^\s]+)$/iD',$auth,$matches))
    growthHttpError(401,'authentication_required','auth');

try {
    $config=growthConfig(__DIR__.'/config/config.json');
    try {$principal=growthAuthenticate($config,$matches[1]);}
    catch (RuntimeException $e) {growthHttpError(growthAuthStatus($e),$e->getMessage(),'auth');}
    $command=$_GET['command']??'status';
    $selected=$_GET['instance']??null;
    $commands=growthApiCommands();
    if (!is_string($command)||!isset($commands[$command])) growthHttpError(400,'unknown_command');
    if ($selected!==null&&!is_string($selected)) growthHttpError(400,'unknown_instance');
    if ($command==='operations'&&$selected===null) growthHttpError(400,'operation_instance_required');
    try {$config=growthPrincipalScope($config,$principal,$selected,$commands[$command]['authorization']);}
    catch (RuntimeException $e) {growthHttpError(growthAuthStatus($e),$e->getMessage(),'auth');}
    $methods=growthApiMethods($commands[$command]);$method=$_SERVER['REQUEST_METHOD']??'';
    if (!in_array($method,$methods,true)) {
        header('Allow: '.implode(', ',$methods));growthHttpError(405,'method_not_allowed');
    }
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    if ($command==='operations') {
        if ($selected===null) growthHttpError(400,'operation_instance_required');
        if ($method==='POST'&&array_key_exists('query',$_GET)) growthHttpError(400,'intent_ambiguous_query');
        try {$q=growthIntentInput($method==='GET'?($_GET['query']??null):file_get_contents('php://input'));}
        catch (Throwable $e) {growthHttpReply(200,['format_version'=>GROWTH_FORMAT,'command'=>$command,
            'instance'=>$selected,'ok'=>false,'error'=>growthError($e,'intent_input')]);}
        if (growthIntentMethod($q)!==$method) {
            header('Allow: '.growthIntentMethod($q));growthHttpError(405,'method_not_allowed');
        }
        growthHttpReply(200,growthOperationRun($config,$selected,$q,$principal['instances'][$selected],true));
    }
    if ($command==='campaign_operations') {
        if ($selected===null) growthHttpError(400,'operation_instance_required');
        try {$q=growthOperationInput(file_get_contents('php://input'));}
        catch (Throwable $e) {growthHttpReply(200,['format_version'=>GROWTH_FORMAT,'command'=>$command,
            'instance'=>$selected,'ok'=>false,'error'=>growthError($e,'operation_input')]);}
        $capability=growthOperationCapability($q);
        try {$config=growthPrincipalScope($config,$principal,$selected,$capability);}
        catch (RuntimeException $e) {growthHttpError(growthAuthStatus($e),$e->getMessage(),'auth');}
        growthHttpReply(200,growthOperationRun($config,$selected,$q,
            $capability==='coordinate'?$principal['instances'][$selected]:null));
    }
    $days=null;$campaign=null;$cohortDays=null;$customerQuery=null;
    if ($command==='capabilities') {
        $customerQuery=$_GET['query']??null;
        try {growthApiCapabilityInput($customerQuery);}
        catch (Throwable $e) {growthHttpError(400,growthError($e,'request')['code']);}
    }
    if ($command==='intelligence'&&array_key_exists('days',$_GET)) {
        try {
            if (!is_string($_GET['days'])) throw new RuntimeException('cohort_invalid_days');
            $cohortDays=growthCohortDays($_GET['days']);
        } catch (Throwable) {growthHttpError(400,'cohort_invalid_days');}
    }
    if ($command==='experiment_review') {
        $customerQuery=$_GET['query']??null;
        try {growthExperimentLearningInput($customerQuery);}
        catch(Throwable $e) {growthHttpError(400,'experiment_invalid_view');}
    }
    if (in_array($command,['outcomes','experiment_review','campaign_journey'],true)) {
        try {$days=growthMeasurementDays($_GET['days']??null);}
        catch (Throwable) {growthHttpError(400,'measurement_invalid_days');}
    }
    if (in_array($command,['measurements','outcomes','experiment_review','campaign_journey'],true)) {
        $campaign=$_GET['campaign']??null;
        if ($campaign!==null&&(!is_string($campaign)||trim($campaign)===''))
            growthHttpError(400,'measurement_invalid_campaign');
    }
    if (in_array($command,['customer','customers'],true)) {
        if ($command==='customer'&&$selected===null) growthHttpError(400,'customer_instance_required');
        $customerQuery=$_GET['query']??null;
        try {growthCustomerInput($command,$customerQuery);}
        catch (Throwable $error) {growthHttpError(400,growthError($error,'request')['code']);}
    }
    if ($command==='decision_intelligence') {
        $customerQuery=$_GET['query']??null;
        try {growthDecisionInput($customerQuery,$selected);}
        catch (Throwable $error) {growthHttpError(400,growthError($error,'request')['code']);}
    }
    if ($command==='purchased_volume') {
        $customerQuery=$_GET['query']??null;
        try {growthPurchaseInput($customerQuery,$selected);}
        catch (Throwable $error) {growthHttpError(400,growthError($error,'request')['code']);}
    }
    if ($command==='analytics') {
        if ($method==='POST'&&array_key_exists('query',$_GET)) growthHttpError(400,'analytics_ambiguous_query');
        $customerQuery=$method==='POST'?file_get_contents('php://input'):($_GET['query']??null);
        try {growthAnalyticsInput($customerQuery);}
        catch (Throwable $error) {growthHttpError(400,growthError($error,'request')['code']);}
    }
    if (in_array($command,['commercial_quote','audience_preview'],true)) {
        if ($selected===null) growthHttpError(400,'commercial_instance_required');
        if ($method==='POST'&&array_key_exists('query',$_GET)) growthHttpError(400,'commercial_ambiguous_query');
        $customerQuery=$method==='POST'?file_get_contents('php://input'):($_GET['query']??null);
        try {growthCommercialInput($command,$customerQuery);}
        catch (Throwable $error) {growthHttpError(400,growthError($error,'request')['code']);}
    }
    if ($command==='catalogue') {
        $customerQuery=$_GET['query']??null;
        try {growthCatalogueInput($customerQuery);}
        catch (Throwable $error) {growthHttpError(400,growthError($error,'request')['code']);}
    }
    // Check process capability before recording an attempt. Cached read
    // operations need no child processes and remain available independently.
    if (growthApiCommands()[$command]['requires_native_process']) {
        try {growthGeneratorPhp();}
        catch (Throwable $error) {
            growthHttpReply(503,['format_version'=>GROWTH_FORMAT,'ok'=>false,
                'error'=>growthError($error,$command.'_capability')]);
        }
    }
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    // A valid command may contain a mix of successful and failed instances.
    // Retain the exact CLI envelope; consumers check ok and individual states.
    if ($command==='openapi') growthHttpReply(200,growthApiOpenApi());
    growthHttpReply(200,growthRun($config,$command,$selected,$days,$campaign,$cohortDays,$customerQuery));
} catch (Throwable $error) {
    // Do not expose configuration details or underlying exception text.
    growthHttpError(503,'api_unavailable','application');
}
