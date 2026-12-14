"""Read-only CRM consumer oracle over the released Native's own disposable suite.

No Native checkout modifications, live installation, external transport, or
duplicated service execution. Observe its existing report checkpoints only.
"""
import collections
import json
from pathlib import Path
import secrets
import subprocess
import sys

crm=Path(__file__).resolve().parents[1]
native=Path(sys.argv[1]).resolve()
for root in (crm,native):
    assert not subprocess.check_output(["git","-C",str(root),"status","--porcelain"],text=True).strip()
    print("SOURCE",root,subprocess.check_output(["git","-C",str(root),"rev-parse","HEAD"],text=True).strip(),flush=True)
sys.path.insert(0,str(native/"tools"))
import test_wallet_first_service_execution as suite
run=suite.run_fixture_php
observations=collections.Counter()
fixture_key=secrets.token_urlsafe(24)
projection=r"""
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
chdir($argv[1]);
require_once 'src/Finance/PromotionReports.php';
require_once 'src/Finance/ServiceRewards.php';
require_once $argv[2].'/src/native_reward_evidence.php';
$GLOBALS['telegramWebhookSecret']=getenv('ACHBOT_FIXTURE_EVIDENCE_KEY');
$db=new mysqli('localhost','root','',$argv[4],0,$argv[3]);
$db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
try {
    $id=(int)$argv[5];
    $q=achbotProviderStatement($db,'SELECT DISTINCT service_operation_id FROM discount_redemptions WHERE discount_id=? AND service_operation_id IS NOT NULL','i',[$id]);
    $ids=array_map('intval',array_column($q->get_result()->fetch_all(MYSQLI_ASSOC),'service_operation_id'));$q->close();
    $support=growthNativeRewardLoad($db);
    if ($support!=='supported') throw new RuntimeException('fixture_native_support');
    $now=(int)$db->query("SELECT TIMESTAMPDIFF(MICROSECOND,'1970-01-01 00:00:00',UTC_TIMESTAMP(6))")->fetch_row()[0];
    $rows=growthNativeRewardPage($db,$ids,$support,$now);
    $counts=[];$totals=['promised'=>0,'pending'=>0,'bonus'=>0,'unknown'=>0];
    foreach ($rows as $r) {
        $state=$r['native_reward_state'];
        $counts[$state]=($counts[$state]??0)+1;
        switch ($state) {
            case 'reserved': $totals['promised']+=$r['native_reward_maximum_toman']; break;
            case 'pending': $totals['pending']+=$r['native_reward_earned_toman']; break;
            case 'credited': $totals['bonus']+=$r['native_reward_credited_toman']; break;
            case 'released': break;
            case 'unknown': ++$totals['unknown']; break;
            default: throw new RuntimeException('fixture_unexpected_claim_state');
        }
    }
    echo json_encode(['counts'=>$counts,'totals'=>$totals],JSON_THROW_ON_ERROR);
} finally {$db->rollback();}
"""
def observe(work,env,driver,source_root,fixture_db,mysqli_mode,op,**kw):
    env=dict(env,ACHBOT_FIXTURE_EVIDENCE_KEY=fixture_key)
    p=run(work,env,driver,source_root,fixture_db,mysqli_mode,op,**kw)
    if op!="promotion_report" or p.returncode: return p
    r=json.loads(p.stdout)
    report=r.get("result") if r.get("ok") else None
    if not isinstance(report,dict) or "promised" not in report: return p
    # The owned runner is the only database locator. Refuse all other paths.
    assert Path(work).name.startswith("achbot-access-native-")
    assert (Path(work)/".achbot-access-db").is_file()
    assert fixture_db==suite.DB
    q=subprocess.run(["php","-r",projection,str(source_root),str(crm),str(Path(work)/"mysql.sock"),fixture_db,str(kw["rule"])],
        env=env,capture_output=True,text=True,timeout=25)
    assert q.returncode==0,q.stderr
    observed=json.loads(q.stdout)
    expected={k:report[k] for k in ("promised","pending","bonus","unknown")}
    assert observed["totals"]==expected,(observed,expected)
    observations.update(observed["counts"])
    print("CRM_NATIVE_REWARD_REPORT_PARITY",json.dumps(observed,sort_keys=True),flush=True)
    return p
suite.run_fixture_php=observe
sys.argv=[str(native/"tools/test_wallet_first_service_execution.py"),"--run-disposable","--section","subject-evidence","--mysqli-mode","strict"]
suite.main()
assert all(observations[x]>0 for x in ("reserved","pending","credited","released")),dict(observations)
print("CRM_NATIVE_REWARD_ACTUAL_PROJECTION_PASS",json.dumps(dict(observations),sort_keys=True),flush=True)
