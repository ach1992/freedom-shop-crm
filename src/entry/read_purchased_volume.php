<?php
declare(strict_types=1);

if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
ini_set('display_errors','0');
require_once dirname(__DIR__).'/purchased_volume_native.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$stage='purchase_input';$identity=['format_version'=>GROWTH_FORMAT];
try {
    if ($argc!==2||$argv[1]!=='--crm-stdin') throw new RuntimeException('purchase_invalid_transport');
    $in=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $instance=$in['instance'];$options=$in['query'];unset($in);
    $identity+=['source_id'=>growthSourceId($instance),'query_sha256'=>hash('sha256',growthJson($options))];
    if (isset($options['customer_detail'])) {
        require_once dirname(__DIR__).'/planning.php';
        $detail=growthCustomerInput('customer',(object)$options['customer_detail']);
        if ($detail['customer_id']!==$options['customer_id']||!in_array($detail['section'],['orders','payments','operations'],true))
            throw new RuntimeException('customer_detail_contract');
        $selection=null;
        $result=growthCustomerSource($instance,$stage,'customer',$detail,$selection,true)['result'];
    } else $result=growthPurchaseRead($instance,$options,$stage);
    echo growthJson($identity+['ok'=>true,'result'=>$result]).PHP_EOL;
} catch(Throwable $e) {
    echo growthJson($identity+['ok'=>false,'error'=>growthError($e,$stage)]).PHP_EOL;exit(1);
}
