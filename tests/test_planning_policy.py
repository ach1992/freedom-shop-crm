import copy
import csv
import importlib.util
import json
import hashlib
import tempfile
import subprocess
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("prepare_policy", ROOT / "scripts/prepare_planning_policy.py")
MODULE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(MODULE)


class PlanningPolicyTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory(prefix="crm-policy-fixture-")
        self.addCleanup(tmp.cleanup)
        root = Path(tmp.name)
        self.source = root / "policy.json"
        groups = [
            ("sample-alpha", "alpha", [10001, 10002], [10003]),
            ("sample-beta", "beta", [20001], [20002, 20003]),
        ]
        self.records = []
        self.measurements = []
        start = 1700000000
        for i, (cid, instance, treatment, control) in enumerate(groups):
            payload = {"arms": {"treatment": treatment, "control": control}}
            raw = json.dumps(payload).encode()
            name = cid + ".json"
            (root / name).write_bytes(raw)
            self.records.append(dict(campaign_id=cid, instance=instance,
                measurement_end=start + 30 * 86400,
                source=dict(path=name, sha256=hashlib.sha256(raw).hexdigest(), selector=["arms"]),
                expected_counts=dict(treatment=len(treatment), control=len(control))))
            for arm, ids in payload["arms"].items():
                with (root / (cid + "-" + arm + ".csv")).open("w") as stream:
                    writer = csv.DictWriter(stream, fieldnames=["contact_uid"])
                    writer.writeheader()
                    writer.writerows({"contact_uid": uid} for uid in ids)
            self.measurements.append(dict(campaign_id=cid, instance=instance, db="sample_"+instance+"_db",
                start=start, admission_days=14, primary_endpoint="unique_positive_completed_buy_or_renew",
                scope_server_ids=[6101 + 20*i, 6109 + 20*i], binding="scheduled", rule_id=100+i, broadcast_id=200+i,
                automation_id=300+i, template_id=400+i))
        self.spec = dict(format_version=1, reservations=self.records, test_accounts=None, proposals=[])
        self.source.write_text(json.dumps(self.spec))

    def test_synthetic_immutable_evidence(self):
        policy = MODULE.normalize(self.spec, self.source.parent)
        groups = policy["reservations"]
        treatment = [uid for g in groups for uid in g["treatment"]]
        control = [uid for g in groups for uid in g["control"]]
        self.assertEqual((len(groups), len(treatment), len(control)), (2, 3, 3))
        self.assertEqual(len(set(treatment + control)), 6)
        self.assertIsNone(policy["test_accounts"])
        self.assertEqual(policy["proposals"], [])
        for g in groups:
            for arm in ("treatment", "control"):
                path = self.source.parent / (g["campaign_id"] + "-" + arm + ".csv")
                with path.open() as stream:
                    ids = [int(r["contact_uid"]) for r in csv.DictReader(stream)]
                self.assertEqual(sorted(ids), sorted(g[arm]))

    def test_synthetic_measurement_binding_inventory(self):
        records = self.measurements
        reservations = {r["campaign_id"]: r for r in self.spec["reservations"]}
        self.assertEqual({r["campaign_id"] for r in records}, set(reservations))
        for r in records:
            ref = reservations[r["campaign_id"]]
            self.assertEqual(r["instance"], ref["instance"])
            self.assertEqual(r["start"] + 30 * 86400, ref["measurement_end"])
            self.assertEqual(r["admission_days"], 14)
            self.assertNotIn("arms", r)
            self.assertEqual(r["binding"], "scheduled")
            self.assertNotEqual(r["broadcast_id"], r["template_id"])
        self.assertEqual(len({(r["instance"], r["broadcast_id"]) for r in records}), len(records))
        code = """require 'src/measurements.php';
        $doc=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
        echo growthJson(array_map('growthMeasurementValidate',$doc->measurements));"""
        out = subprocess.run(["php", "-r", code], input=json.dumps({"measurements": records}),
                             text=True, cwd=ROOT, capture_output=True, check=True, timeout=10)
        self.assertEqual(json.loads(out.stdout), [dict(r, source_id=None) for r in records])

    def test_protection_unknown_and_explicit_empty(self):
        for value in (None, []):
            spec = dict(format_version=1, reservations=value, test_accounts=value)
            policy = MODULE.normalize(spec, self.source.parent)
            self.assertEqual(policy["reservations"], value)
            self.assertEqual(policy["test_accounts"], value)
        policy = MODULE.normalize({"format_version": 1}, self.source.parent)
        self.assertIsNone(policy["reservations"])
        self.assertIsNone(policy["test_accounts"])

    def test_malformed_protection_shapes(self):
        for field in ("reservations", "test_accounts"):
            for value in (False, True, {}, {"0": 10001}, 0, "", "[]"):
                with self.subTest(field=field, value=value):
                    spec = dict(format_version=1, reservations=[], test_accounts=[])
                    spec[field] = value
                    with self.assertRaises(ValueError):
                        MODULE.normalize(spec, self.source.parent)
        for record in ([], False, None):
            with self.subTest(record=record), self.assertRaises(ValueError):
                MODULE.normalize(dict(format_version=1, reservations=[record]), self.source.parent)
        spec = copy.deepcopy(self.spec)
        spec["reservations"][0]["source"]["selector"] = {}
        with self.assertRaises(ValueError):
            MODULE.normalize(spec, self.source.parent)

    def test_malformed_source_arm_shapes(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            path = root / "arms.json"
            for arm in ("treatment", "control"):
                for value in ({}, {"0": 10001}, False, None, "[]"):
                    with self.subTest(arm=arm, value=value):
                        payload = {"treatment": [], "control": []}
                        payload[arm] = value
                        raw = json.dumps(payload).encode()
                        path.write_bytes(raw)
                        spec = dict(format_version=1, reservations=[
                            dict(campaign_id="synthetic", instance="alpha",
                                 source=dict(path="arms.json", sha256=hashlib.sha256(raw).hexdigest(), selector=[]))])
                        with self.assertRaises(ValueError):
                            MODULE.normalize(spec, root)

    def test_wrong_digest_and_counts(self):
        for field in ("digest", "count"):
            spec = copy.deepcopy(self.spec)
            if field == "digest":
                spec["reservations"][0]["source"]["sha256"] = "0" * 64
            else:
                spec["reservations"][0]["expected_counts"]["treatment"] += 1
            with self.assertRaises(ValueError):
                MODULE.normalize(spec, self.source.parent)


if __name__ == "__main__":
    unittest.main()
