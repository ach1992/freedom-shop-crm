"""Stable asset identities and deterministic build from the selected Git tree."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
import zipfile

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/"scripts"))
from build_release import build, predecessor
from runtime_package import archive_contents, member_digest

class ReleasePackageTests(unittest.TestCase):
    def test_exact_reproducible_assets(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)/"repo";root.mkdir()
            def git(*args):
                return subprocess.check_output(["git","-C",str(root),*args])
            git("init","-q");git("config","user.name","fixture");git("config","user.email","fixture@example.invalid")
            for name,data in {
                "api.php":"<?php echo 'synthetic';",
                "src/runtime.php":"<?php function growthJson($x){return json_encode($x,JSON_THROW_ON_ERROR);}",
                "src/schema_migrations.php":"<?php function growthSchemaMigrations(){return ['0001'=>['synthetic'=>true]];}",
                "scripts/runtime-files.txt":"api.php\nsrc\n",
                "config/config.json":'{"private":"synthetic non-runtime value"}',
            }.items():
                p=root/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_text(data)
            git("add",".");git("commit","-qm","trusted fixture")
            rev=git("rev-parse","HEAD").decode().strip()
            # Current worktree is not the selected artifact source.
            (root/"api.php").write_text("<?php echo 'uncommitted';")
            first=Path(tmp)/"first";second=Path(tmp)/"second"
            m=build("v0.1.0",rev,first,root,["a"*40])
            n=build("v0.1.0",rev,second,root,["a"*40])
            self.assertEqual(m,n)
            self.assertEqual(m["commit"],rev)
            self.assertEqual(m["runtime_sha256"],member_digest(archive_contents(rev,root)))
            self.assertEqual(set(m["migrations"]),{"0001"})
            self.assertEqual(m["qualified_native_commits"],["a"*40])
            for file in first.iterdir():
                self.assertEqual(file.read_bytes(),(second/file.name).read_bytes())
            with zipfile.ZipFile(first/m["archive"]["name"]) as z:
                self.assertNotIn("config/config.json",z.namelist())
                self.assertEqual(z.read("api.php"),b"<?php echo 'synthetic';")
            for line in (first/"SHA256SUMS").read_text().splitlines():
                digest,name=line.split("  ",1)
                self.assertEqual(digest,hashlib.sha256((first/name).read_bytes()).hexdigest())
            old,old_sha=predecessor(rev,Path(tmp)/"predecessor.json",root)
            self.assertNotIn("version",old)
            self.assertEqual(old["kind"],"manual_predecessor")
            self.assertEqual(old["runtime_sha256"],m["runtime_sha256"])
            self.assertEqual(old["migrations"],m["migrations"])
            self.assertEqual(old_sha,hashlib.sha256((Path(tmp)/"predecessor.json").read_bytes()).hexdigest())
            with self.assertRaisesRegex(ValueError,"already exists"):
                build("v0.1.0",rev,first,root)
            with self.assertRaisesRegex(ValueError,"Stable version"):
                build("main",rev,Path(tmp)/"invalid",root)

if __name__=="__main__":
    unittest.main()
