<?php
declare(strict_types=1);

require_once __DIR__.'/runtime.php';
require_once __DIR__.'/principals.php';
require_once __DIR__.'/lifecycle.php';
require_once __DIR__.'/native_source.php';
require_once __DIR__.'/state.php';
require_once __DIR__.'/planning.php';
require_once __DIR__.'/measurements.php';
require_once __DIR__.'/intelligence.php';
require_once __DIR__.'/customers.php';
require_once __DIR__.'/purchased_volume.php';
require_once __DIR__.'/decision.php';
require_once __DIR__.'/review.php';

require_once __DIR__.'/campaign_operations.php';
require_once __DIR__.'/durable_intents.php';
require_once __DIR__.'/durable_plans.php';

require_once __DIR__.'/catalogue.php';
require_once __DIR__.'/analytics.php';
require_once __DIR__.'/commercial.php';
require_once __DIR__.'/api_contract.php';

function growthRun(array $config,string $command,?string $selected=null,?int $days=null,?string $campaign=null,?array $cohortDays=null,mixed $customerQuery=null): array {
    $stage='config';
    try {
        if (!isset(growthApiCommands()[$command])||in_array($command,['campaign_operations','operations'],true))
            throw new RuntimeException('unknown_command');
        if ($selected!==null && !array_key_exists($selected,growthVisibleInstances($config)))
            throw new RuntimeException('unknown_instance');
        if ($command==='capabilities') return growthApiCapabilities($config,$customerQuery);
        if ($command==='openapi') return ['format_version'=>GROWTH_FORMAT,'command'=>'openapi','ok'=>true,'document'=>growthApiOpenApi()];
        if ($command==='catalogue') return growthCatalogueRun($config,$selected,$customerQuery);
        if ($command==='decision_intelligence') return growthDecisionRun($config,$selected,$customerQuery);
        if ($command==='purchased_volume') return growthPurchaseRun($config,$selected,$customerQuery);
        if ($command==='analytics') return growthAnalyticsRun($config,$selected,$customerQuery);
        if (in_array($command,['commercial_quote','audience_preview'],true))
            return growthCommercialRun($config,$command,$selected,$customerQuery);
        if (in_array($command,['customers','customer'],true))
            return growthCustomerRun($config,$command,$selected,$customerQuery);
        if (in_array($command,['measurements','outcomes'],true))
            return growthMeasurementRun($config,$command,$selected,$days,$campaign);
        if ($command==='intelligence') return growthIntelligenceRun($config,$selected,$cohortDays);
        if (in_array($command,['experiment_review','campaign_journey'],true)) {
            $learning=$command==='experiment_review'&&growthExperimentLearningInput($customerQuery);
            return growthExperimentRun($config,$selected,$days,$campaign,$command==='campaign_journey',$learning);
        }
        if ($command==='planning') return growthPlanningRun($config,$selected);
        if ($command==='opportunities') return growthOpportunitiesRun($config,$selected);
        $instances=$selected===null?growthVisibleInstances($config):[$selected=>$config['instances'][$selected]];
        $results=[];$failed=false;
        foreach ($instances as $key=>$instance) {
            $key=(string)$key;
            $db=null;
            try {
                $stage='instance_config';
                growthValidateInstance($key,$instance,$config['analytics']);
                $stage='analytics_connect';
                $db=growthConnect($config['analytics']);
                $stage='analytics_state';
                $result=match($command) {
                    'refresh'=>growthRefresh($db,$key,$instance),
                    'review'=>growthSnapshotRun($db,$key,$instance,'review',
                        static function(array $i,string &$phase) use($config,$key) {
                            $internal=$config;unset($internal['_authorized_instances']);
                            return growthReviewExtract($internal,$key,$i,$phase);
                        }),
                    'review_status'=>growthStatus($db,$key,$instance,true,'review'),
                    default=>growthStatus($db,$key,$instance,$command!=='status')
                };
                if (in_array($command,['review','review_status'],true)) {
                    $result['review_report']=$result['result']->review??null;
                    try {
                        $result['configured_review_days']=growthReviewDays($instance);
                        $result['review_window_matches_config']=$result['review_report']===null?null:
                            $result['review_report']->days===$result['configured_review_days'];
                    } catch (Throwable $e) {
                        $result['configured_review_days']=null;
                        $result['review_window_matches_config']=null;
                        $result['review_config_error']=growthError($e,'review_config');
                    }
                    unset($result['result']);
                    if (growthScopeRestricted($config)&&$result['review_report']!==null)
                        $result['review_report']->planning_policy=growthPublicPolicySummary($config,
                            isset($result['review_report']->planning_policy)?(array)$result['review_report']->planning_policy:null);
                }
                if ($command==='lifecycle' || $command==='segments') {
                    if (isset($result['result'])) {
                        $result[$command]=$result['result']->{$command};
                        $result['limitations']=$result['result']->limitations;
                        unset($result['result']);
                    }
                }
                if (in_array($command,['refresh','review'],true) && $result[$command]!=='success') $failed=true;
                if (in_array($command,['lifecycle','segments'],true) && !isset($result[$command])) $failed=true;
                $results[$key]=$result;
            } catch (Throwable $error) {
                $failed=true;
                $results[$key]=['instance'=>$key,'name'=>is_array($instance)&&is_string($instance['name']??null)?$instance['name']:$key,'freshness'=>'unverified',
                    'error'=>growthError($error,$stage)];
            } finally {if ($db!==null) $db->close();}
        }
        return ['format_version'=>GROWTH_FORMAT,'command'=>$command,'ok'=>!$failed,'instances'=>(object)$results];
    } catch (Throwable $error) {
        return ['format_version'=>GROWTH_FORMAT,'ok'=>false,'error'=>growthError($error,$stage)];
    }
}
