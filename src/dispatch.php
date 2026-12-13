<?php
declare(strict_types=1);

// Transport-independent admission and dispatch. HTTP, trusted CLI and
// the authenticated Owner console share these validators and permissions.
require_once __DIR__.'/application.php';

final class GrowthDispatchFailure extends RuntimeException {
    public function __construct(public readonly int $status,string $code,
        public readonly string $stage='request',public readonly array $allow=[]) {
        parent::__construct($code);
    }
}
function growthDispatchError(int $status,string $code,string $stage='request',array $allow=[]): never {
    throw new GrowthDispatchFailure($status,$code,$stage,$allow);
}
function growthDispatchReply(int $status,array $body): array {return ['status'=>$status,'body'=>$body];}

/** Only trusted transport adapters supply principal, method and transport.
 * A null method selects the registered CLI command/action method. */
function growthDispatchRequest(array $config,?array $principal,mixed $command,mixed $selected,
    ?string $method,array $params=[],mixed $body=null,string $transport='api'): array {
    $commands=growthApiCommands();
    if (!is_string($command)||!isset($commands[$command])) growthDispatchError(400,'unknown_command');
    if ($selected!==null&&!is_string($selected)) growthDispatchError(400,'unknown_instance');
    if ($command==='operations'&&$selected===null) growthDispatchError(400,'operation_instance_required');
    if ($principal===null && ($transport!=='cli'||in_array($command,['campaign_operations','operations'],true)))
        growthDispatchError(401,'authentication_required','auth');
    try {if ($principal!==null) $config=growthPrincipalScope($config,$principal,$selected,$commands[$command]['authorization']);}
    catch (RuntimeException $e) {growthDispatchError(growthAuthStatus($e),$e->getMessage(),'auth');}
    $methods=growthApiMethods($commands[$command]);
    if ($method===null&&$transport!=='cli') growthDispatchError(405,'method_not_allowed','request',$methods);
    $inferMethod=$method===null;$method??=$commands[$command]['method'];
    $config['_principal_transport']=$transport;
    if (!in_array($method,$methods,true)) {
        growthDispatchError(405,'method_not_allowed','request',$methods);
    }
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    if ($command==='operations') {
        if ($method==='POST'&&array_key_exists('query',$params)) growthDispatchError(400,'intent_ambiguous_query');
        try {$q=growthIntentInput($method==='GET'?($params['query']??null):$body);}
        catch (Throwable $e) {return growthDispatchReply(200,['format_version'=>GROWTH_FORMAT,'command'=>$command,
            'instance'=>$selected,'ok'=>false,'error'=>growthError($e,'intent_input')]);}
        if (!$inferMethod&&growthIntentMethod($q)!==$method) {
            growthDispatchError(405,'method_not_allowed','request',[growthIntentMethod($q)]);
        }
        return growthDispatchReply(200,growthOperationRun($config,$selected,$q,$principal['instances'][$selected],true));
    }
    if ($command==='campaign_operations') {
        if ($selected===null) growthDispatchError(400,'operation_instance_required');
        try {$q=growthOperationInput($body);}
        catch (Throwable $e) {return growthDispatchReply(200,['format_version'=>GROWTH_FORMAT,'command'=>$command,
            'instance'=>$selected,'ok'=>false,'error'=>growthError($e,'operation_input')]);}
        $capability=growthOperationCapability($q);
        try {$config=growthPrincipalScope($config,$principal,$selected,$capability);}
        catch (RuntimeException $e) {growthDispatchError(growthAuthStatus($e),$e->getMessage(),'auth');}
        return growthDispatchReply(200,growthOperationRun($config,$selected,$q,
            $capability==='coordinate'?$principal['instances'][$selected]:null,false,
            ($q['operation']==='execute'||(in_array($q['operation'],['transition','registry','allocation'],true)&&($q['action']??null)==='execute'))?$body:null));
    }
    $days=null;$campaign=null;$cohortDays=null;$customerQuery=null;
    if ($command==='capabilities') {
        $customerQuery=$params['query']??null;
        try {growthApiCapabilityInput($customerQuery);}
        catch (Throwable $e) {growthDispatchError(400,growthError($e,'request')['code']);}
    }
    if ($command==='intelligence'&&array_key_exists('days',$params)) {
        try {
            if (!is_string($params['days'])) throw new RuntimeException('cohort_invalid_days');
            $cohortDays=growthCohortDays($params['days']);
        } catch (Throwable) {growthDispatchError(400,'cohort_invalid_days');}
    }
    if ($command==='experiment_review') {
        $customerQuery=$params['query']??null;
        try {growthExperimentLearningInput($customerQuery);}
        catch(Throwable $e) {growthDispatchError(400,'experiment_invalid_view');}
    }
    if (in_array($command,['outcomes','experiment_review','campaign_journey'],true)) {
        try {$days=growthMeasurementDays($params['days']??null);}
        catch (Throwable) {growthDispatchError(400,'measurement_invalid_days');}
    }
    if (in_array($command,['measurements','outcomes','experiment_review','campaign_journey'],true)) {
        $campaign=$params['campaign']??null;
        if ($campaign!==null&&(!is_string($campaign)||trim($campaign)===''))
            growthDispatchError(400,'measurement_invalid_campaign');
    }
    if (in_array($command,['customer','customers'],true)) {
        if ($command==='customer'&&$selected===null) growthDispatchError(400,'customer_instance_required');
        $customerQuery=$params['query']??null;
        try {growthCustomerInput($command,$customerQuery);}
        catch (Throwable $error) {growthDispatchError(400,growthError($error,'request')['code']);}
    }
    if ($command==='decision_intelligence') {
        $customerQuery=$params['query']??null;
        try {growthDecisionInput($customerQuery,$selected);}
        catch (Throwable $error) {growthDispatchError(400,growthError($error,'request')['code']);}
    }
    if ($command==='purchased_volume') {
        $customerQuery=$params['query']??null;
        try {growthPurchaseInput($customerQuery,$selected);}
        catch (Throwable $error) {growthDispatchError(400,growthError($error,'request')['code']);}
    }
    if ($command==='analytics') {
        if ($method==='POST'&&array_key_exists('query',$params)) growthDispatchError(400,'analytics_ambiguous_query');
        $customerQuery=$method==='POST'?$body:($params['query']??null);
        try {growthAnalyticsInput($customerQuery);}
        catch (Throwable $error) {growthDispatchError(400,growthError($error,'request')['code']);}
    }
    if (in_array($command,['commercial_quote','audience_preview'],true)) {
        if ($selected===null) growthDispatchError(400,'commercial_instance_required');
        if ($method==='POST'&&array_key_exists('query',$params)) growthDispatchError(400,'commercial_ambiguous_query');
        $customerQuery=$method==='POST'?$body:($params['query']??null);
        try {growthCommercialInput($command,$customerQuery);}
        catch (Throwable $error) {growthDispatchError(400,growthError($error,'request')['code']);}
    }
    if ($command==='catalogue') {
        $customerQuery=$params['query']??null;
        try {growthCatalogueInput($customerQuery);}
        catch (Throwable $error) {growthDispatchError(400,growthError($error,'request')['code']);}
    }
    // Check process capability before recording an attempt. Cached read
    // operations need no child processes and remain available independently.
    if ($transport!=='cli'&&$commands[$command]['requires_native_process']) {
        try {growthGeneratorPhp();}
        catch (Throwable $error) {
            return growthDispatchReply(503,['format_version'=>GROWTH_FORMAT,'ok'=>false,
                'error'=>growthError($error,$command.'_capability')]);
        }
    }
    // A valid command may contain a mix of successful and failed instances.
    // Retain the exact CLI envelope; consumers check ok and individual states.
    return growthDispatchReply(200,growthRun($config,$command,$selected,$days,$campaign,$cohortDays,$customerQuery));
}
