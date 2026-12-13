"""Pure split and private manifest contract checks (no database)."""
import json
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class AllocationTests(unittest.TestCase):
    def php(self, code, *args, stdin=None):
        return subprocess.run(["php", "-r",
                               'require "src/runtime.php";require "src/allocation.php";' + code,
                               *args], cwd=ROOT, text=True, input=stdin, capture_output=True, timeout=20)

    def split(self, ids, bps, seed="synthetic-seed"):
        p = self.php('echo growthJson(growthAllocationSplit(json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR),"fixture",$argv[1],(int)$argv[2]));',
                     seed, str(bps), stdin=json.dumps(ids))
        self.assertEqual(p.returncode, 0, p.stderr)
        return json.loads(p.stdout)

    def test_determinism_and_apportionment(self):
        ids = {i: f"cohort|recency|{i%7}" for i in range(1, 138)}
        a = self.split(ids, 7000)
        b = self.split(dict(reversed(list(ids.items()))), 7000)
        self.assertEqual(a, b)
        t, c = a["arms"]["treatment"], a["arms"]["control"]
        self.assertEqual(len(t), 96)
        self.assertEqual(set(t + c), set(ids))
        self.assertFalse(set(t) & set(c))
        self.assertEqual(sum(s["treatment"] for s in a["strata"]), len(t))
        self.assertEqual(sum(s["control"] for s in a["strata"]), len(c))
        self.assertTrue(all(abs(s["treatment"] - .7*s["candidates"]) < 1 for s in a["strata"]))
        self.assertNotEqual(a["arms"], self.split(ids, 7000, "different")["arms"])

    def test_small_and_large_no_ceiling(self):
        self.assertFalse(self.split({}, 5000)["comparison_available"])
        self.assertFalse(self.split({1:"only"}, 5000)["comparison_available"])
        for bps in (0,10000):
            one_arm=self.split({1:"s",2:"s"},bps)
            self.assertFalse(one_arm["comparison_available"])
            self.assertEqual(len(one_arm["arms"]["treatment"]),0 if bps==0 else 2)
        a = self.split({i:f"s{i%19}" for i in range(1, 12004)}, 3333)
        self.assertEqual(len(a["arms"]["treatment"]), 4001)
        self.assertEqual(len(a["arms"]["control"]), 8002)

    def test_split_input_and_exclusive_output(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "draft.json"
            p = self.php('growthWritePrivateManifest($argv[1],["test"=>true]);', str(path))
            self.assertEqual(p.returncode, 0, p.stderr)
            self.assertEqual(path.stat().st_mode & 0o777, 0o600)
            original = path.read_bytes()
            p = self.php('try{growthWritePrivateManifest($argv[1],["test"=>false]);}catch(RuntimeException $e){echo $e->getMessage();exit(1);}', str(path))
            self.assertEqual(p.returncode, 1)
            self.assertEqual(p.stdout, "allocation_output_not_created")
            self.assertEqual(path.read_bytes(), original)
            spec = {"format_version":1,"splits":[{"proposal_id":"p","seed":"s","treatment_basis_points":5000}]}
            code = '''
$p=["proposals"=>["test"=>[["id"=>"p"]]]];
try{growthAllocationSpec(json_decode($argv[1],false,512,JSON_THROW_ON_ERROR),$p);}
catch(RuntimeException $e){echo $e->getMessage();exit(1);}
'''
            self.assertEqual(self.php(code, json.dumps(spec)).returncode, 0)
            for field, value in (("proposal_id","missing"),("seed",""),("treatment_basis_points",-1),
                                 ("treatment_basis_points",10001),("treatment_basis_points","5000")):
                invalid = json.loads(json.dumps(spec))
                invalid["splits"][0][field] = value
                self.assertEqual(self.php(code, json.dumps(invalid)).returncode, 1)
            spec["splits"].append(spec["splits"][0])
            self.assertEqual(self.php(code, json.dumps(spec)).returncode, 1)


if __name__ == "__main__":
    unittest.main()
