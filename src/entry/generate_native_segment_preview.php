<?php
if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
// Read-only native segment preview; execute from deployed bot directory.
if (getenv('ACH_ANALYTICS_FORMAT')==='queries') {
    require_once dirname(__DIR__,2).'/scripts/native_query_bundle.php';
    growthInstallGeneratorErrorHandler();
}
require 'src/Customers/Audience.php';
require 'src/Customers/MarketingPreference.php';
$now=(int)getenv('ACH_ANALYTICS_ASOF');
if ($now<=0) throw new RuntimeException('cutoff required');
function hist(string $metric,string $operator,int $count,int $days=0):array {
 return ['kind'=>'history','metric'=>$metric,'operator'=>$operator,'count'=>$count,'days'=>$days];
}
function spend(string $operator,int $amount,int $days=0):array {
 return ['kind'=>'net_spend','operator'=>$operator,'amount'=>$amount,'days'=>$days];
}
function allOf(array ...$xs):array{return ['kind'=>'all','conditions'=>$xs];}
function anyOf(array ...$xs):array{return ['kind'=>'any','conditions'=>$xs];}
$nonAgent=['kind'=>'agent','value'=>false];
$noValid=['kind'=>'subscription','status'=>'no_valid'];
$valid=['kind'=>'subscription','status'=>'valid'];
$never=allOf($nonAgent,$noValid,hist('buy','exactly',0),spend('exactly',0));
$repeat=anyOf(hist('buy','at_least',2),allOf(hist('buy','at_least',1),hist('renew','at_least',1)),hist('renew','at_least',2));
$defs=[
 'new_never_paid_3_30'=>allOf($never,['kind'=>'registered','operator'=>'at_least','days'=>3],['kind'=>'registered','operator'=>'at_most','days'=>30]),
 'abandoned_first_buy_30'=>allOf($never,['kind'=>'abandoned_buy','days'=>30]),
 'repeat_lapsed_38_91_proxy'=>allOf($nonAgent,$noValid,$repeat,spend('at_least',1),spend('at_least',1,91),spend('exactly',0,38)),
 'older_paid_lapsed_over91'=>allOf($nonAgent,$noValid,spend('at_least',1),spend('exactly',0,91)),
 'active_paid'=>allOf($nonAgent,$valid,spend('at_least',1)),
 'expiring_7'=>allOf($nonAgent,['kind'=>'subscription','status'=>'expiring','days'=>7],spend('at_least',1)),
 'active_volume_buyers_90'=>allOf($nonAgent,$valid,hist('volume','at_least',1,90),spend('at_least',1)),
 'active_time_buyers_90'=>allOf($nonAgent,$valid,hist('time','at_least',1,90),spend('at_least',1)),
 'verified_trial_no_purchase'=>allOf($never,['kind'=>'trial_received']),
];
if (getenv('ACH_ANALYTICS_DEFINITIONS')==='1') {echo json_encode($defs,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;exit;}
$allowed=achbotAudienceRecipientPredicate().' AND '.achbotMarketingEnabledSql();
$structured=getenv('ACH_ANALYTICS_FORMAT')==='queries';
if (!$structured) echo "SET SESSION TRANSACTION READ ONLY; SET SESSION max_statement_time=8; START TRANSACTION WITH CONSISTENT SNAPSHOT;\n";
$selects=[];
foreach($defs as $name=>$def) {
 [$sql,$params]=achbotAudienceCompile($def,$now);
 foreach($params as $param) {if(!is_int($param)) throw new RuntimeException('parameter type');$sql=preg_replace('/\?/',(string)$param,$sql,1);}
 $selects[$name]="SELECT '$name' AS segment,COUNT(*) matched,SUM(IF(($allowed) AND COALESCE(u.isAdmin,0)=0,1,0)) permitted_by_local_flags FROM users u WHERE ($sql)";
}
if ($structured) {
 require_once dirname(__DIR__,2).'/scripts/native_query_bundle.php';
 growthQueryBundle($selects);
} else echo implode(";\n",$selects).";\nCOMMIT;\n";
