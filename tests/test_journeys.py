"""Typed supplemental bindings and synthetic campaign source evidence."""
import copy
import json
import hashlib
import subprocess
import unittest
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]

def validate(doc):
    php="""require 'src/campaign_journey.php';
    try {$d=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
        echo growthJson(['ok'=>true,'records'=>array_map('growthJourneyValidate',$d->journeys)]);
    } catch(Throwable $e) {echo growthJson(['ok'=>false,'error'=>growthError($e,'fixture')]);}"""
    return json.loads(subprocess.run(["php","-r",php],cwd=ROOT,input=json.dumps(doc),text=True,
                                     capture_output=True,check=True,timeout=10).stdout)

class JourneyBindingsTests(unittest.TestCase):
    def test_synthetic_occurrence_inventory(self):
        sample = json.loads((ROOT / "config/campaign_measurements.example.json").read_text())["measurements"][0]
        m = {}
        doc = {"format_version": 1, "journeys": []}
        expected = {}
        for i, instance in enumerate(("alpha", "beta")):
            cid = "fixture-campaign-" + instance
            orig = dict(sample, campaign_id=cid, instance=instance, db="sample_"+instance+"_db",
                        broadcast_id=300+i, rule_id=400+i, automation_id=500+i, template_id=600+i)
            m[cid] = orig
            digest = hashlib.sha256(("synthetic-audience-"+instance).encode()).hexdigest()
            occurrence = dict(broadcast_id=700+i, automation_id=800+i, template_id=900+i,
                              segment_id=100+i, role="reminder", occurrence_at=1700001000+i,
                              audience_sha256=digest)
            expected[cid] = dict(occurrence)
            doc["journeys"].append(dict(campaign_id=cid, instance=instance, source_id=None,
                measurement_sha256=None, original_broadcast_id=orig["broadcast_id"], rule_id=orig["rule_id"],
                occurrences=[occurrence]))
        self.assertEqual({j["campaign_id"] for j in doc["journeys"]}, set(m))
        for j in doc["journeys"]:
            orig = m[j["campaign_id"]]
            self.assertEqual((j["instance"], j["original_broadcast_id"], j["rule_id"]),
                             (orig["instance"], orig["broadcast_id"], orig["rule_id"]))
            self.assertEqual(j["occurrences"], [expected[j["campaign_id"]]])
            self.assertNotEqual(j["occurrences"][0]["broadcast_id"], orig["broadcast_id"])
            self.assertNotIn("arms", j)
        self.assertTrue(validate(doc)["ok"])
    def test_typed_identity_and_duplicate_contract(self):
        doc=json.loads((ROOT/"config/campaign_journeys.example.json").read_text())
        self.assertTrue(validate(doc)["ok"])
        for field,value in (("broadcast_id","106"),("broadcast_id",True),("automation_id",None),
                            ("template_id",106),("occurrence_at",0),("audience_sha256","not-a-digest"),("segment_id",None)):
            bad=copy.deepcopy(doc);bad["journeys"][0]["occurrences"][0][field]=value
            self.assertFalse(validate(bad)["ok"],(field,value))
        bad=copy.deepcopy(doc);bad["journeys"][0]["occurrences"]*=2
        self.assertEqual(validate(bad)["error"]["code"],"journey_duplicate_occurrence")
        bad=copy.deepcopy(doc);bad["journeys"][0]["occurrences"][0]["broadcast_id"]=103
        self.assertEqual(validate(bad)["error"]["code"],"journey_duplicate_occurrence")
        manual=copy.deepcopy(doc);manual["journeys"][0]["occurrences"]=[dict(broadcast_id=200,role="follow_up")]
        self.assertTrue(validate(manual)["ok"])
        manual["journeys"][0]["occurrences"]=[]
        self.assertTrue(validate(manual)["ok"])

if __name__=="__main__":
    unittest.main()
